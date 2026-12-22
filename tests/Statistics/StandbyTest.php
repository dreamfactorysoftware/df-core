<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Dims;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Guard;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\NodeFiles;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Pauses;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\RunLock;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Standby;

/**
 * The second place for a storage that is slow, full or does not answer: which place takes a request, what ends the use
 * of memory, how files get from there to the storage and the database, and how every place stays within its limit.
 * In all of it every request is counted exactly once.
 */
class StandbyTest extends StatsDbTestCase
{
    /** @var resource[] */
    private array $held = [];

    public function tearDown(): void
    {
        foreach ($this->held as $h) {
            is_resource($h) && fclose($h);
        }
        parent::tearDown();
    }

    /** Another process works on the storage since $seconds (a second open file description conflicts like one). */
    private function occupy(int $slot, int $seconds = 0): void
    {
        $f = $this->mem() . '/' . Recorder::SLOT . $slot;
        $h = fopen($f, 'c');
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB));
        touch($f, time() - $seconds);
        $this->held[$slot] = $h;
    }

    private function free(int $slot): void
    {
        fclose($this->held[$slot]);
    }

    private function append(int $n = 1, bool $sent = true, array $f = []): array
    {
        $r = Recorder::append(str_repeat($this->line($f + ['ts' => time()]), $n), time(), $sent);

        return [$r[0], str_starts_with($r[1], $this->shm . '/') ? 'memory' :
            (str_starts_with($r[1], $this->dir . '/') ? 'storage' : 'temp'),
            preg_match('/-(\d+)\.seg$/', $r[2], $m) ? (int)$m[1] : 0];
    }

    /** Writes to the storage fail. */
    private function breakStorage(): void
    {
        SegmentWriter::$hooks = ['write' => fn($fh, string $data) =>
            str_starts_with(stream_get_meta_data($fh)['uri'], $this->dir . '/') ? false : fwrite($fh, $data)];
    }

    private function noted(): array
    {
        $f = $this->mem() . '/' . Pauses::FILE;

        return is_file($f) ? array_map(fn($l) => json_decode($l, true),
            array_values(array_filter(explode("\n", file_get_contents($f))))) : [];
    }

    /** [first, last, requests, other] over all cells of the gap marker. */
    private function counted(): array
    {
        $r = [0, 0, 0, 0];
        foreach (str_split(file_get_contents($this->mem() . '/' . Recorder::GAP_FILE), 16) as $cell) {
            [, $f, $t, $n, $o] = unpack('V4', $cell);
            if ($f > 0) {
                $r = [$r[0] ? min($r[0], $f) : $f, max($r[1], $t), $r[2] + $n, $r[3] + $o];
            }
        }

        return $r;
    }

    private function state(string $prefix): array
    {
        return array_map(fn($v) => json_decode($v, true), $this->c->table('stat_state')
            ->where('name', 'like', $prefix . '%')->pluck('value', 'name')->all());
    }

    // ---- which place takes a request ------------------------------------------------------------------------------

    public function testAFailedWriteGoesToMemoryAndStartsAHold()
    {
        $this->assertSame([SegmentWriter::CREATED, 'storage', 0], $this->append());
        $this->breakStorage();
        $this->assertSame([SegmentWriter::CREATED, 'memory', Recorder::PART_HOLD], $this->append());
        $this->assertSame('failed', Standby::hold()[1]);
        // during the hold the storage is not touched
        SegmentWriter::$hooks = ['after_open' => fn(string $p) => $this->assertStringStartsNotWith($this->dir . '/', $p)];
        $this->assertSame([SegmentWriter::APPENDED, 'memory', Recorder::PART_HOLD], $this->append());
    }

    public function testASlowWriteIsKeptAndTheNextRequestsGoToMemoryUntilTheStorageIsFastAgain()
    {
        Recorder::$slow = 0.0;
        $this->assertSame([SegmentWriter::CREATED, 'storage', 0], $this->append());
        $this->assertSame('slow', Standby::hold()[1]);
        $this->assertSame('memory', $this->append()[1]);
        // two seconds later one request tries the storage: still slow, so the hold goes on from its start
        touch($this->mem() . '/' . Recorder::SINCE_FILE, time() - 100);
        touch($this->mem() . '/' . Recorder::HOLD_FILE, time() - Recorder::PROBE);
        $this->assertSame('storage', $this->append()[1]);
        $this->assertSame('memory', $this->append()[1]);
        $this->assertSame([], $this->noted());
        // where the client waits for this work it is tried less often
        Recorder::$slow = 0.25;
        touch($this->mem() . '/' . Recorder::HOLD_FILE, time() - Recorder::PROBE);
        $this->assertSame('memory', $this->append(1, false)[1]);
        touch($this->mem() . '/' . Recorder::HOLD_FILE, time() - Recorder::PROBE_WAITING);
        $this->assertSame('storage', $this->append(1, false)[1]);
        $this->assertNull(Standby::hold());
        $n = $this->noted();
        $this->assertCount(1, $n);
        $this->assertSame(['hold', 'slow'], [$n[0]['c'], $n[0]['r']]);
        $this->assertEqualsWithDelta(100, $n[0]['u'] - $n[0]['f'], 2);
        $this->assertSame('storage', $this->append()[1]);
        // a hold dated ahead (the clock was set back) does not last until then
        Recorder::startHold($this->mem(), 'slow', time());
        touch($this->mem() . '/' . Recorder::HOLD_FILE, time() + 3600);
        $this->assertSame('storage', $this->append()[1]);
        $this->assertNull(Standby::hold());
    }

    public function testAStorageThatDoesNotAnswerIsNoticedByTheNextRequest()
    {
        $this->occupy(0);   // another request is writing right now
        $this->assertSame([SegmentWriter::CREATED, 'memory', Recorder::PART_MEMORY], $this->append());
        $this->assertNull(Standby::hold(), 'busy is no trouble');
        $this->free(0);
        $this->occupy(0, Recorder::STUCK);
        $t = microtime(true);
        $this->assertSame('memory', $this->append()[1]);
        $this->assertLessThan(0.05, microtime(true) - $t);
        $this->assertSame('hung', Standby::hold()[1]);
        $this->assertSame([SegmentWriter::APPENDED, 'memory', Recorder::PART_HOLD], $this->append());
        // maintenance sets its lock ahead: a long run is not taken for a stuck one
        Recorder::endHold($this->mem());
        $this->free(0);
        Standby::withStorage(function () {
            clearstatcache();
            $this->assertGreaterThan(time() + 300, filemtime($this->mem() . '/' . Recorder::SLOT . '1'));
        });
    }

    public function testMemoryThatIsFullIsSkipped()
    {
        $this->mem();
        Recorder::$shmSpace = fn() => [67108864, 16777215];   // less than a quarter is free
        $this->occupy(0);
        $this->assertSame([SegmentWriter::CREATED, 'storage', 0], $this->append(), 'through the other lock');
        $this->assertNull(Standby::hold());
        Recorder::startHold($this->mem(), 'failed', time());
        $this->assertSame([SegmentWriter::CREATED, 'temp', Recorder::PART_TEMP], $this->append());
        // the limit of its own files counts as well
        $this->free(0);
        Recorder::$shmSpace = fn() => [67108864, 67108864];
        Recorder::keepUsed($this->mem(), Recorder::PART_MEMORY, Recorder::MEMORY_LIMIT);
        $this->assertSame([SegmentWriter::APPENDED, 'temp', Recorder::PART_TEMP], $this->append());
        Recorder::keepUsed($this->mem(), Recorder::PART_MEMORY, Recorder::MEMORY_LIMIT - 1);
        $this->assertSame([SegmentWriter::CREATED, 'memory', Recorder::PART_HOLD], $this->append());
        // a small file system in memory has a smaller limit
        Recorder::$shmSpace = fn() => [4194304, 4194304];
        $this->assertSame(1048576, Recorder::memoryLimit($this->mem()));
        $this->assertSame([], $this->noted());
        $this->assertSame([0, 0, 0, 0], $this->counted());
    }

    public function testAStorageOverItsLimitIsSkippedWithoutAHold()
    {
        $this->mem();
        // the storage and the temp directory share one limit
        Recorder::keepUsed($this->mem(), Recorder::PART_STORAGE, intdiv(Recorder::STORAGE_LIMIT, 2));
        Recorder::keepUsed($this->mem(), Recorder::PART_TEMP, intdiv(Recorder::STORAGE_LIMIT, 2));
        $this->assertSame([SegmentWriter::CREATED, 'memory', Recorder::PART_MEMORY], $this->append());
        $this->assertNull(Standby::hold());
        // a figure that is too old is measured again
        touch($this->mem() . '/.used-' . Recorder::PART_STORAGE, time() - Recorder::USED_FOR);
        $this->assertSame([SegmentWriter::CREATED, 'storage', 0], $this->append());
        // the limit can be raised, never lowered
        $this->setConfig(['df.stats.segment_cap_mb' => 1]);
        $this->assertSame(Recorder::STORAGE_LIMIT, Recorder::storageLimit());
        $this->setConfig(['df.stats.segment_cap_mb' => 128]);
        $this->assertSame(2 * Recorder::STORAGE_LIMIT, Recorder::storageLimit());
    }

    public function testWhatNoPlaceTakesIsCountedWithItsTimes()
    {
        $this->mem();
        Recorder::$shmSpace = fn() => [67108864, 0];
        $this->occupy(0, 10);
        $this->occupy(1);
        $t = time();
        $r = $this->append(3);
        $this->assertSame(SegmentWriter::COUNTED, $r[0]);
        Recorder::append($this->line(['ts' => $t]) . $this->line(['ts' => $t, 'kind' => 'i', 'origin' => 'script']) .
            $this->line(['ts' => $t, 'origin' => 'scheduler']), $t + 7);
        $this->assertSame([$t, $t + 7, 4, 2], $this->counted());
        $this->assertSame([], $this->segments($this->mem()));
        // the storage is back: the marker goes into the notes of the day, once
        $this->free(0);
        $this->free(1);
        Recorder::$shmSpace = fn() => [67108864, 67108864];
        Recorder::endHold($this->mem());
        Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $this->assertSame([0, 0, 0, 0], $this->counted(), 'a new marker');
        $rows = array_values($this->state(Pauses::RECORDING));
        $this->assertCount(1, $rows);
        $this->assertSame([[$t, $t + 7, 4, 2, 'no_place']], $rows[0]['gaps']);
        $this->assertSame(['.', '..'], array_values(array_filter(scandir($this->mem()),
            fn($f) => !preg_match('/^\.[a-z0-9_-]+$/', $f))));
    }

    public function testTheMarkerCountsExactlyWithManyProcesses()
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl not available');
        }
        $mem = $this->mem();
        $t = time();
        $pids = [];
        for ($i = 0; $i < 40; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                for ($j = 0; $j < 500; $j++) {
                    Recorder::addGap($mem, 1, 2, $t + $i, $t + $i);
                }
                posix_kill(getmypid(), SIGKILL);   // leave without the shutdown handlers of the test runner
            }
            $pids[] = $pid;
        }
        // meanwhile the flusher takes the marker out of use several times
        for ($i = 0; $i < 5; $i++) {
            usleep(3000);
            Standby::takeMarker($mem);
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        usleep(1000);
        Standby::takeMarker($mem);
        Pauses::fold($this->c, 1, $t + 60, $mem, true);
        $n = 0;
        $o = 0;
        foreach ($this->state(Pauses::RECORDING) as $row) {
            $n += array_sum(array_column($row['gaps'], 2));
            $o += array_sum(array_column($row['gaps'], 3));
        }
        $this->assertSame([20000, 40000], [$n, $o]);
    }

    public function testTheMarkerStaysWhileTheNextOneCannotBeMade()
    {
        $mem = $this->mem();
        $t = time();
        Recorder::addGap($mem, 1, 0, $t, $t);
        mkdir($mem . '/' . Recorder::GAP_FILE . '.' . getmypid() . '.tmp');   // in the way of the new file
        $this->assertFalse(Standby::takeMarker($mem));
        Recorder::addGap($mem, 1, 0, $t, $t);
        $this->assertSame([$t, $t, 2, 0], $this->counted());
        rmdir($mem . '/' . Recorder::GAP_FILE . '.' . getmypid() . '.tmp');
        // interrupted between the second name and the new file: nothing is stored twice
        link($mem . '/' . Recorder::GAP_FILE, $mem . '/' . Recorder::GAP_FILE . '.0a0b0c0d.ing');
        $this->assertFalse(Pauses::pending($mem, true), 'still in use');
        $this->assertTrue(Standby::takeMarker($mem));
        $this->assertCount(1, glob($mem . '/' . Recorder::GAP_FILE . '.*.ing'));
        $this->assertSame([0, 0, 0, 0], $this->counted());
        // a request that opened it before may still be counting: it is stored by a later run
        $this->assertFalse(Pauses::pending($mem));
        touch($mem . '/' . Recorder::GAP_FILE . '.0a0b0c0d.ing', time() - 5);
        $this->assertTrue(Pauses::pending($mem));
        $this->assertFalse(Standby::takeMarker($mem), 'nothing counted');
    }

    public function testInstallationsThatShareMemoryDoNotMix()
    {
        $a = $this->mem();
        $this->setConfig(['app.key' => 'base64:' . base64_encode(str_repeat("\x02", 32))]);
        $b = $this->mem();
        $this->assertNotSame($a, $b);
        $this->setConfig(['database.connections.' . static::CONN . '.database' => '/other.sqlite',
            'database.default' => static::CONN]);
        $this->assertNotSame($b, $this->mem());
    }

    public function testWithWindowsRulesTheSecondPlaceIsUsedToo()
    {
        Recorder::$windows = true;
        $temp = SegmentWriter::tempRoot() . '/' . NodeIdentity::key();
        $this->assertSame($temp, $this->mem());
        $this->breakStorage();
        $r = Recorder::append($this->line(['ts' => time() - 3600]), time() - 3600);
        $this->assertSame([SegmentWriter::CREATED, $temp], [$r[0], $r[1]]);
        SegmentWriter::$hooks = null;
        $this->assertSame('failed', Standby::hold()[1]);
        $this->assertSame(1, Flusher::run()['segments']);
        $this->occupy(0, 5);
        Recorder::endHold($this->mem());
        $r = Recorder::append($this->line(['ts' => time()]), time());
        $this->assertSame($temp, $r[1]);
        $this->assertSame('hung', Standby::hold()[1]);
        $this->free(0);
        Recorder::endHold($this->mem());
        $rep = Flusher::run(null, ['now' => time() + 900]);
        $this->assertSame([1, 1], [$rep['moved'], $rep['lines']]);
        $this->assertSame([], $this->segments($temp));
        $this->assertSame(2, $this->sum('stat_bucket', 'n'));
    }

    public function testMemoryThatCannotBeWrittenIsNotUsedAndWhatWasKeptElsewhereIsStoredOnce()
    {
        $shm = $this->mem();
        // the file system in memory refuses writes from now on (mounted read-only): its lock file no longer opens
        $lock = $shm . '/' . Recorder::SLOT . '0';
        unlink($lock);
        mkdir($lock);
        $this->assertSame([SegmentWriter::CREATED, 'storage', 0], $this->append(), 'a working storage still takes it');
        $temp = SegmentWriter::tempRoot() . '/' . NodeIdentity::key();
        $this->assertSame($temp, Recorder::memory(), 'the temp directory takes the role of memory');
        $this->breakStorage();
        $this->assertSame([SegmentWriter::CREATED, 'temp', Recorder::PART_HOLD], $this->append(2));
        $this->assertSame('failed', Standby::hold()[1]);
        // what no place takes is counted there
        $t = time();
        $this->assertTrue(Recorder::addGap($temp, 3, 1, $t, $t));
        // memory works again: what the temp directory holds is stored once, its count and its hold too
        rmdir($lock);
        file_put_contents($lock, 'x');
        SegmentWriter::$hooks = null;
        $this->assertSame($shm, Recorder::memory());
        $this->assertSame('storage', $this->append()[1]);
        Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $this->assertSame(4, $this->sum('stat_bucket', 'n'));
        $this->assertSame([], $this->segments($temp));
        $rows = array_values($this->state(Pauses::RECORDING));
        $this->assertCount(1, $rows);
        $this->assertSame([[$t, $t, 3, 1, 'no_place']], $rows[0]['gaps']);
        $this->assertSame('failed', $rows[0]['holds'][0][2]);
        $this->assertFileDoesNotExist($temp . '/' . Recorder::HOLD_FILE);
        $this->assertSame(0, Flusher::run(null, ['all' => true, 'wait_ms' => 0])['segments']);
        $this->assertCount(1, $this->state(Pauses::RECORDING), 'nothing twice');
        $this->assertSame([[$t, $t, 3, 1, 'no_place']], array_values($this->state(Pauses::RECORDING))[0]['gaps']);
        $this->assertCount(1, array_values($this->state(Pauses::RECORDING))[0]['holds']);
    }

    public function testAStopNotesTheHoldSoFarAndItGoesOn()
    {
        $now = time();
        $this->append();
        Recorder::startHold($this->mem(), 'hung', $now - 100);
        Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $r = array_values($this->state(Pauses::RECORDING));
        $this->assertCount(1, $r);
        $this->assertSame('hung', Standby::hold()[1], 'the hold goes on');
        $this->assertSame([$now - 100, 'hung'], [$r[0]['holds'][0][0], $r[0]['holds'][0][2]]);
        $this->assertEqualsWithDelta($now, $r[0]['holds'][0][1], 2);
        // when it ends, only the rest is added: one period, its seconds counted once
        clearstatcache();
        $this->assertEqualsWithDelta($now, filemtime($this->mem() . '/' . Recorder::SINCE_FILE), 2);
        Recorder::endHold($this->mem());
        Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $r = array_values($this->state(Pauses::RECORDING));
        $this->assertCount(1, $r[0]['holds']);
        $this->assertEqualsWithDelta(101, $r[0]['s'], 3);
    }

    public function testALockFileThatWasRemovedIsMadeAgain()
    {
        $shm = $this->mem();
        unlink($shm . '/' . Recorder::SLOT . '0');
        $this->assertSame([SegmentWriter::CREATED, 'storage', 0], $this->append());
        $this->assertSame($shm, Recorder::memory());
        $this->assertFileExists($shm . '/' . Recorder::SLOT . '0');
    }

    // ---- access to the storage outside the recorder ---------------------------------------------------------------

    public function testMaintenanceLeavesTheStorageAloneDuringAHold()
    {
        $ran = 0;
        $fn = function () use (&$ran) {
            $ran++;

            return Standby::withStorage(fn() => 'inner', 'no');
        };
        $this->assertSame('inner', Standby::withStorage($fn, 'no'), 'runs can be nested');
        Recorder::startHold($this->mem(), 'hung', time());
        $this->assertSame('no', Standby::withStorage($fn, 'no'));
        Recorder::endHold($this->mem());
        $this->occupy(1);
        $this->assertSame('no', Standby::withStorage($fn, 'no'), 'another run is at it');
        $t = microtime(true);
        $this->assertSame('no', Standby::withStorage($fn, 'no', 0.3));
        $this->assertGreaterThan(0.25, microtime(true) - $t, 'console commands may wait for it');
        $this->free(1);
        $this->assertSame(1, $ran);
        $this->assertSame('inner', Standby::withStorage($fn, 'no'));
        // without a private directory there is nothing to coordinate with
        $this->noMemory();
        $this->assertSame('inner', Standby::withStorage($fn, 'no'));
    }

    public function testWithoutTrafficMaintenanceTriesTheStorageItself()
    {
        Recorder::startHold($this->mem(), 'hung', time() - 90);
        $hold = $this->mem() . '/' . Recorder::HOLD_FILE;
        touch($hold, time() - 30);
        $this->assertFalse(Standby::withStorage(fn() => true, false), 'requests try it');
        touch($hold, time() - Standby::PROBE_AFTER);
        Recorder::$slow = 0.0;
        $this->assertFalse(Standby::withStorage(fn() => true, false), 'it answers, but slowly');
        clearstatcache();
        $this->assertEqualsWithDelta(time(), filemtime($hold), 2);
        Recorder::$slow = 0.25;
        touch($hold, time() - Standby::PROBE_AFTER);
        $this->assertTrue(Standby::withStorage(fn() => true, false));
        $this->assertNull(Standby::hold());
        $this->assertSame('hung', $this->noted()[0]['r']);
        $this->assertSame([], array_diff(scandir($this->store()), ['.', '..']));
    }

    public function testNothingIsLoggedToAStorageThatDoesNotAnswer()
    {
        $logged = [];
        Guard::$logger = function (string $m) use (&$logged) {
            $logged[] = $m;
        };
        Recorder::startHold($this->mem(), 'hung', time());
        Guard::log('x', 'first');
        $this->assertSame([], $logged);
        Recorder::endHold($this->mem());
        Guard::log('x', 'second');   // the throttle did not start with the message that was held back
        Guard::log('x', 'third');
        $this->assertSame(['second'], $logged);
    }

    public function testTheOwnerOfTheStorageIsLookedUpByOneProcessAtATime()
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('needs a root run');
        }
        $calls = 0;
        Standby::$stat = function () use (&$calls) {
            $calls++;

            return [33, 33];
        };
        $this->assertSame([33, 33], Standby::owner());
        $this->assertSame([33, 33], Standby::owner());
        $this->assertSame(1, $calls);
        $this->assertTrue(Flusher::noNewFiles());
        // the console run works in the web server's directory, which it creates for that user
        Recorder::asUser(null);
        $mem = $this->mem();
        $this->assertStringContainsString('-33/', $mem);
        clearstatcache();
        foreach ([$mem, dirname($mem), $mem . '/' . Recorder::GAP_FILE, $mem . '/' . Recorder::SLOT . '1'] as $f) {
            $this->assertSame(33, fileowner($f), $f);
        }
        // another root process is looking (and hangs): this one uses what was found last
        Recorder::asUser(0);
        $root = $this->mem();
        $h = fopen($root . '/.owner', 'r');
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB));
        Standby::reset();
        Standby::$stat = fn() => $this->fail('must not look');
        $this->assertSame([33, 33], Standby::owner());
        fclose($h);
    }

    public function testMountsInTheContainersOwnFileSystemAreRecognised()
    {
        $info = "21 1 0:20 / / rw,relatime - overlay overlay rw\n" .
            "22 21 0:21 / /proc rw - proc proc rw\n" .
            "30 21 8:1 /v /opt/dreamfactory/storage rw,relatime shared:1 - ext4 /dev/sda1 rw\n" .
            "31 21 8:1 /w /opt/my\\040files rw,relatime - xfs /dev/sda2 rw\n";
        $this->assertSame('ext4', Standby::mountType('/opt/dreamfactory/storage/framework/stats', $info));
        $this->assertSame('overlay', Standby::mountType('/opt/dreamfactory/storage2', $info));
        $this->assertSame('xfs', Standby::mountType('/opt/my files/x', $info));
        $this->assertSame('', Standby::mountType('/x', ''));
        // then closed files are stored at once instead of after five minutes
        $p = SegmentWriter::period();
        $off = NodeIdentity::offset();
        $start = intdiv(time() - 2 * $p - $off, $p) * $p + $off;
        $this->segment($start, $this->line(['ts' => $start]));
        $now = $start + $p + Flusher::GRACE + 10;
        $this->assertSame(0, Flusher::run(null, ['now' => $now])['segments']);
        Standby::$ephemeral = true;
        $this->assertSame(1, Flusher::run(null, ['now' => $now])['segments']);
    }

    // ---- from memory to the storage and the database --------------------------------------------------------------

    /** Records $n requests in memory at time $t; returns the file's name without extension. */
    private function inMemory(int $t, int $n, bool $hold = false, array $f = []): string
    {
        $part = $hold ? Recorder::PART_HOLD : Recorder::PART_MEMORY;
        $base = SegmentWriter::segmentName($t, NodeIdentity::offset(), SegmentWriter::period()) . '-' . $part;
        file_put_contents($this->mem() . '/' . $base . '.seg', '#' . bin2hex(random_bytes(8)) . "\n" .
            str_repeat($this->line($f + ['ts' => $t]), $n));

        return $base;
    }

    public function testWithoutAHoldMemoryIsMovedToTheStorageFirst()
    {
        $now = time();
        $a = $this->inMemory($now - $now % 60 - SegmentWriter::period() * 2, 3);
        $raw = file_get_contents($this->mem() . '/' . $a . '.seg');
        $this->inMemory($now, 1);   // still being written
        Backoff::failed('db', 'db_unavailable');
        $rep = Flusher::run();
        $this->assertSame(['backoff', 1, 0], [$rep['stopped'], $rep['moved'], $rep['segments']]);
        $this->assertSame([$a . '.seg'], $this->segments($this->store()), 'same name');
        $this->assertSame($raw, file_get_contents($this->store() . '/' . $a . '.seg'));
        $this->assertCount(1, $this->segments($this->mem()));
        Backoff::succeeded('db');
        $this->assertSame(3, Flusher::run(null, ['force' => true])['lines']);
        // a run for the current requests takes the one still being written, too
        $this->assertSame(1, Flusher::run(null, ['current' => true, 'wait_ms' => 0])['lines']);
        $this->assertSame(4, $this->sum('stat_bucket', 'n'));
        $this->assertSame([], $this->state(Pauses::BACKUP), 'memory used because of a busy lock is not reported');
    }

    public function testDuringAHoldMemoryIsStoredWithoutTouchingTheStorage()
    {
        $t = time() - 3600;
        $this->segment($t - 600, $this->line(['ts' => $t]));
        $this->inMemory($t, 5, true);
        $this->inMemory($t + 600, 1, true, ['origin' => 'scheduler']);
        Recorder::startHold($this->mem(), 'hung', time() - 100);
        $rep = Flusher::run();
        $this->assertSame([null, 2, 6, 'waiting'], [$rep['stopped'], $rep['segments'], $rep['lines'], $rep['storage']]);
        $this->assertSame([], $this->segments($this->mem()));
        $this->assertCount(1, $this->segments($this->store()));
        $this->assertSame(0, (int)$this->c->table('stat_node')->value('storage_ok'));
        $this->assertSame([5], array_values($this->state(Pauses::BACKUP)), 'requests from outside');
        // the rollup needs only the database, and goes on
        $this->assertSame(1 + 1, Rollup::maybeRun(null, ['force' => true])['folded']);
        $this->occupy(1);   // even while a run of maintenance hangs on the storage
        Recorder::endHold($this->mem());
        $this->inMemory($t + 1200, 2);
        $rep = Flusher::run(null, ['current' => true, 'wait_ms' => 0]);
        $this->assertSame([null, 1, 'waiting'], [$rep['stopped'], $rep['segments'], $rep['storage']]);
        $this->free(1);
        $rep = Flusher::run();
        $this->assertSame([null, 1], [$rep['stopped'], $rep['segments']]);
        $this->assertSame(1, (int)$this->c->table('stat_node')->value('storage_ok'));
    }

    public function testARunThatHangsOnTheStorageDoesNotStopTheOthers()
    {
        $h = fopen(NodeFiles::path(RunLock::DISK), 'c');
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB));
        $this->held[] = $h;
        $this->inMemory(time() - 3600, 2, true);
        Recorder::startHold($this->mem(), 'hung', time());
        $rep = Flusher::run();
        $this->assertSame([null, 1, 'busy'], [$rep['stopped'], $rep['segments'], $rep['storage']]);
    }

    public function testAFileThatIsAlreadyOnTheStorageIsReplacedOnlyWhenItIsTheSame()
    {
        $t = time() - 3600;
        $a = $this->inMemory($t, 2);
        $path = $this->mem() . '/' . $a . '.seg';
        mkdir($this->store());
        // another file with that name: it stays, and the one in memory waits
        file_put_contents($this->store() . '/' . $a . '.seg', "#0000000000000000\n" . $this->line(['ts' => $t]));
        Backoff::failed('db', 'db_busy', null, time() + 200);
        $this->assertSame(0, Flusher::run()['moved']);
        $this->assertCount(1, $this->segments($this->mem()));
        $this->assertStringStartsWith('#0000000000000000', file_get_contents($this->store() . '/' . $a . '.seg'));
        // an earlier attempt, not complete: replaced
        $kept = glob($this->mem() . '/*.ing')[0];
        file_put_contents($this->store() . '/' . $a . '.seg', substr(file_get_contents($kept), 0, 60));
        $this->assertSame(1, Flusher::run(null, ['now' => time() + 200])['moved']);
        $this->assertSame([], $this->segments($this->mem()));
        Backoff::succeeded('db');
        $this->assertSame(2, Flusher::run()['lines']);
        $this->assertFileDoesNotExist($path);
    }

    public function testMemoryLeftByAnEarlierContainerIsStoredOnce()
    {
        // the container was started again: /dev/shm stayed (one pod), the node key changed
        $other = 'abcdef0123456789';
        $dir = dirname($this->mem()) . '/' . $other;
        $t = time() - 7200;
        $t -= $t % 3600;
        mkdir($dir, 0700);
        file_put_contents($dir . '/' . gmdate('YmdHi', $t) . '-58.seg', "#0123456789abcdef\n" .
            str_repeat($this->line(['ts' => $t]), 3));
        file_put_contents($dir . '/' . Recorder::GAP_FILE, pack('V4', $t, $t + 5, 7, 1) . str_repeat("\0", 4080));
        file_put_contents($dir . '/' . Pauses::FILE, json_encode(['c' => 'hold', 'r' => 'slow', 'f' => $t,
            'u' => $t + 90]) . "\n");
        $id = Flusher::nodeId($this->c, $other, $t, false);
        Sql::setState($this->c, Standby::BEAT . $id, json_encode(['t' => $t, 'b' => $t - 60, 'c' => 0]), $t);
        $this->assertSame(0, Flusher::run()['adopted'], 'it may still be running');
        foreach (scandir($dir) as $f) {
            $f === '..' || touch($dir . '/' . $f, time() - Flusher::ADOPT_IDLE - 10);
        }
        touch($dir, time() - Flusher::ADOPT_IDLE - 10);
        Recorder::startHold($this->mem(), 'hung', time());   // needs no storage
        $rep = Flusher::run();
        $this->assertSame([1, 3], [$rep['adopted'], $rep['lines']]);
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame([], glob(dirname($dir) . '/*.adopt.*'));
        $r = $this->state(Pauses::RECORDING)[Pauses::RECORDING . Sql::day($t) . ':' . $id];
        $this->assertSame([[$t, $t + 90, 'slow']], $r['holds']);
        $this->assertSame([[$t, $t + 5, 7, 1, 'no_place']], $r['gaps']);
        $this->assertSame([0, 0], $r['restarts']);
        $this->assertArrayNotHasKey(Standby::BEAT . $id, $this->state(Standby::BEAT), 'nothing of it is missing');
        $this->assertSame(0, Flusher::run()['segments']);
    }

    public function testAStopStoresEverythingAndWithoutADatabaseMovesIt()
    {
        $now = time();
        $this->inMemory($now, 2, true);
        $this->inMemory($now - 3600, 1);
        $rep = Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $this->assertSame(3, $rep['lines']);
        $this->inMemory($now, 4);
        rename($this->mem() . '/' . $this->segments($this->mem())[0], $this->mem() . '/' .
            substr($this->segments($this->mem())[0], 0, 15) . '.' . $now . '-abcd.ing');   // claimed a moment ago
        $this->c->getSchemaBuilder()->drop('stat_bucket');
        $rep = Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $this->assertSame(['tables_missing', 1], [$rep['stopped'], $rep['moved']]);
        $this->assertSame([], $this->segments($this->mem()), 'memory ends with the container');
        $this->assertCount(1, $this->segments($this->store()));
    }

    // ---- restarts -------------------------------------------------------------------------------------------------

    public function testARestartWithoutACleanStopIsNoticed()
    {
        $now = time();
        $born = fn(int $t) => touch($this->mem() . '/' . Recorder::BORN_FILE, $t);
        $beat = function (bool $clean, int $at) {
            @unlink($this->mem() . '/.beat');
            Standby::beat($this->c, 1, $at, $clean);
        };
        $restarts = fn() => array_column($this->state(Pauses::RECORDING), 'restarts');
        $born($now - 1000);
        $beat(false, $now - 900);
        $beat(false, $now - 500);
        $this->assertSame([], $restarts());
        $born($now - 460);   // new memory 40 s after the last sign of life
        $beat(false, $now - 400);
        $this->assertSame([[1, 40]], $restarts());
        $beat(true, $now - 300);
        $born($now - 100);
        $beat(false, $now - 90);
        $this->assertSame([[1, 40]], $restarts(), 'a clean stop leaves nothing behind');
        $born($now - 90 + 7200);
        $beat(false, $now + 7200);
        $this->assertSame([[2, 40 + Standby::RESTART_SECONDS]], $restarts(), 'at most the time between two runs');
        // the note of a clean stop is taken back by the next run at once
        $beat(true, $now + 7300);
        Standby::beat($this->c, 1, $now + 7301, false);
        $this->assertSame(0, $this->state(Standby::BEAT)[Standby::BEAT . '1']['c']);
        // otherwise the sign of life is written every few minutes
        Standby::beat($this->c, 1, $now + 7302, false);
        $this->assertSame($now + 7301, $this->state(Standby::BEAT)[Standby::BEAT . '1']['t']);
        // a node that never came back
        $day = Sql::day($now + 7301);
        $this->assertSame([0, []], Standby::lost($this->c, $day, $now + 7301 + Flusher::ADOPT_IDLE));
        $this->assertSame([1, [Standby::BEAT . '1']], Standby::lost($this->c, $day, $now + 7302 + Flusher::ADOPT_IDLE));
    }

    public function testTheSignOfLifeSaysAtOnceWhenAHoldBeginsAndEnds()
    {
        $now = time();
        $row = fn() => $this->state(Standby::BEAT)[Standby::BEAT . '1'];
        Standby::beat($this->c, 1, $now - 1000, false);
        $this->assertArrayNotHasKey('h', $row());
        $this->assertFalse(Standby::beatDue($this->mem(), $now - 990));
        $this->assertNull(Standby::heldSince($this->c, $now - 990));
        Recorder::startHold($this->mem(), 'slow', $now - 990);
        $this->assertTrue(Standby::beatDue($this->mem(), $now - 980));
        Standby::beat($this->c, 1, $now - 980, false);   // well within BEAT_EVERY
        $this->assertSame([$now - 980, $now - 990, 0], [$row()['t'], $row()['h'], $row()['e']]);
        $this->assertFalse(Standby::beatDue($this->mem(), $now - 970));
        Standby::beat($this->c, 1, $now - 970, false);
        $this->assertSame($now - 980, $row()['t'], 'nothing changed');
        $this->assertSame($now - 990, Standby::heldSince($this->c, $now - 970));
        Recorder::endHold($this->mem());
        $this->assertTrue(Standby::beatDue($this->mem(), $now - 700));
        Standby::beat($this->c, 1, $now - 700, false);
        $this->assertSame([$now - 990, $now - 700], [$row()['h'], $row()['e']]);
        // later signs of life keep it until HOP_WAIT after its end
        @unlink($this->mem() . '/.beat');
        Standby::beat($this->c, 1, $now - 700 + Rollup::HOP_WAIT - 1, false);
        $this->assertSame([$now - 990, $now - 700], [$row()['h'], $row()['e']]);
        $this->assertSame($now - 990, Standby::heldSince($this->c, $now - 700 + Rollup::HOP_WAIT - 1));
        $this->assertNull(Standby::heldSince($this->c, $now - 700 + Rollup::HOP_WAIT));
        @unlink($this->mem() . '/.beat');
        Standby::beat($this->c, 1, $now - 700 + Rollup::HOP_WAIT, false);
        $this->assertArrayNotHasKey('h', $row());
        $this->assertSame([], array_column($this->state(Pauses::RECORDING), 'restarts'));
    }

    public function testAnMcpRequestThatWaitedOnTheStorageDuringAHoldKeepsItsCalls()
    {
        // during a hold of 25 minutes the request that tried the storage was an MCP tool call: its line waited there
        // until the end, while the call it made to the API was kept in memory and stored at once
        $now = time();
        $t = $now - 1500;
        Recorder::startHold($this->mem(), 'slow', $t - 60);
        $this->segment($t, "#00000000000000aa\n" . $this->line(['ts' => $t, 'channel' => 'mcp', 'svc_id' => 8,
            'mcp_method' => 'tools/call', 'units' => 1, 'trace8' => '5a5a5a5a']));
        $this->inMemory($t, 1, true, ['kind' => 'i', 'origin' => 'mcp', 'trace8' => '5a5a5a5a', 'parent_svc' => 8]);
        $rep = Flusher::run(null, ['now' => $t + 120]);
        $this->assertSame([1, 'waiting'], [$rep['lines'], $rep['storage']]);
        Rollup::maybeRun(null, ['force' => true, 'now' => $now]);
        $this->assertSame(1, $this->rows('stat_hop'), 'the call waits for its request');
        Recorder::endHold($this->mem());
        $rep = Flusher::run(null, ['now' => $now]);
        $this->assertSame([1, null], [$rep['lines'], $rep['storage'] ?? null]);
        Rollup::maybeRun(null, ['force' => true, 'now' => $now]);
        $this->assertSame(2, $this->rows('stat_hop'));
        Rollup::maybeRun(null, ['force' => true, 'now' => $now + Rollup::HOP_WAIT]);
        $this->assertSame(0, $this->rows('stat_hop'));
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['kind' => 'i', 'origin' => 'mcp']));
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['kind' => 'e']));
        $this->assertSame(0, $this->rows('stat_hour', ['flags' => LineFormat::HOP_ORPHAN]));
    }

    public function testMemoryThatMovesToTheOtherPlaceIsNoRestart()
    {
        $now = time();
        $restarts = fn() => array_column($this->state(Pauses::RECORDING), 'restarts');
        $beat = function (int $at) {
            @unlink(Recorder::memory() . '/.beat');   // due now
            Standby::beat($this->c, 1, $at, false);
        };
        $shm = $this->mem();
        touch($shm . '/' . Recorder::BORN_FILE, $now - 1000);
        $beat($now - 900);
        // memory cannot be written for a while: the temp directory takes its role, the first one is still there
        $lock = $shm . '/' . Recorder::SLOT . '0';
        unlink($lock);
        mkdir($lock);
        $temp = Recorder::memory();
        $this->assertNotSame($shm, $temp);
        touch($temp . '/' . Recorder::BORN_FILE, $now - 800);
        $beat($now - 700);
        rmdir($lock);
        touch($lock);
        $this->assertSame($shm, Recorder::memory());
        $beat($now - 600);
        $this->assertSame([], $restarts());
        // memory that is gone is a restart
        $this->rmrf($shm);
        $this->assertSame($shm, $this->mem());
        touch($shm . '/' . Recorder::BORN_FILE, $now - 500);
        $this->rmrf($temp);
        $beat($now - 400);
        $this->assertSame([[1, 100]], $restarts());
    }

    public function testTheStopCommandNotesACleanStop()
    {
        $this->inMemory(time(), 2);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('df:stats', ['action' => 'flush', '--all' => true]));
        $beat = array_values($this->state(Standby::BEAT));
        $this->assertSame([1, 1], [count($beat), $beat[0]['c']]);
        // requests go on after all: the first one starts a run, which takes the note back at once
        $r = Recorder::append($this->line(['ts' => time()]), time());
        $this->assertSame(SegmentWriter::CREATED, $r[0]);
        Flusher::$early = true;
        Flusher::onSegmentCreated($r[2], time());
        Sql::$fixed = static::CONN;
        $this->assertSame(0, array_values($this->state(Standby::BEAT))[0]['c']);
    }

    // ---- limits ---------------------------------------------------------------------------------------------------

    /** Lines of mixed traffic in one hour from $t on: several services, users, slow and failed requests, traces. */
    private function traffic(int $t, int $n, int $seed = 1): string
    {
        mt_srand($seed);
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $ts = $t + intdiv($i * 7000, $n);   // across two hours
            $svc = [[5, 'db', 'mysql'], [7, 'pg', 'pgsql'], [6, 'files', 'local_file'], [0, 'nope', '']][mt_rand(0, 3)];
            $f = ['ts' => $ts, 'svc_id' => $svc[0], 'svc_name' => $svc[1], 'svc_type' => $svc[2],
                'verb' => ['GET', 'POST', 'PATCH'][mt_rand(0, 2)],
                'status' => [200, 200, 200, 201, 304, 400, 401, 403, 404, 429, 500, 503][mt_rand(0, 11)],
                'stop' => ['service', 'service', 'service', 'auth'][mt_rand(0, 3)], 'cache' => mt_rand(0, 5) ? 0 : 1,
                'app_id' => mt_rand(1, 5), 'role_id' => mt_rand(0, 3), 'user_id' => mt_rand(0, 20),
                'admin' => mt_rand(0, 9) ? 0 : 1, 'agent_id' => mt_rand(0, 9) ? 0 : mt_rand(1, 3),
                'flags' => (mt_rand(1, 7) << 8) | (mt_rand(0, 3) << 11) | (mt_rand(0, 3) << 13),
                'bytes' => mt_rand(0, 5000), 'dur_ms' => mt_rand(0, 20) ? mt_rand(1, 999) : mt_rand(1000, 9000)];
            if ($i % 10 === 0) {
                // an MCP call and the service calls it made
                $trace = sprintf('%08x', $i + 1);
                $calls = mt_rand(1, 3);
                $out .= $this->line(['ts' => $ts, 'channel' => 'mcp', 'svc_id' => 8, 'svc_name' => 'mcp1',
                    'svc_type' => 'mcp', 'verb' => 'POST', 'mcp_method' => 'tools/call', 'outcome' => 'ok',
                    'units' => $calls, 'trace8' => $trace, 'dur_ms' => 50 + $i % 7]);
                for ($j = 0; $j < $calls; $j++) {
                    $out .= $this->line(['kind' => 'i', 'origin' => 'mcp', 'trace8' => $trace, 'parent_svc' => 8,
                        'agent_id' => 0] + $f);
                }
            }
            $out .= $this->line($f);
        }

        return $out;
    }

    /** 220 lines from $t on of a few kinds, by many users. */
    private function plainTraffic(int $t): string
    {
        $out = '';
        for ($i = 0; $i < 220; $i++) {
            $out .= $this->line(['ts' => $t + $i, 'user_id' => 1 + $i % 40, 'svc_id' => $i % 3 ? 5 : 7,
                'svc_name' => $i % 3 ? 'db' : 'pg', 'status' => $i % 7 ? 200 : 500,
                'origin' => $i % 22 ? 'ext' : 'scheduler']);
        }

        return $out;
    }

    /** What is stored from a file with $lines, compacted to step $level first (0: as it is). */
    private function storedRows(string $lines, int $level, ?int &$size = null): array
    {
        foreach (['stat_segment', 'stat_bucket', 'stat_bucket_ids', 'stat_hop', 'stat_hour'] as $t) {
            $this->c->table($t)->delete();
        }
        $this->rmrf($this->store());
        $path = $this->segment(time() - 90000, "#0123456789abcdef\n" . $lines);
        if ($level > 0) {
            $r = Standby::compact($path, basename($path, '.seg'), $level, time() - 1000);
            $this->assertSame($level, $r[2]);
            $size = $r[1];
        }
        $rep = Flusher::run();
        $this->assertSame([1, 0, 0], [$rep['segments'], $rep['bad_lines'], $rep['bad']]);
        $out = [];
        foreach (['stat_bucket' => 'id', 'stat_hop' => 'id', 'stat_bucket_ids' => ''] as $t => $drop) {
            $out[$t] = $this->c->table($t)->get()->map(function ($r) use ($drop) {
                $r = (array)$r;
                unset($r[$drop], $r['segment_id'], $r['id']);

                return json_encode($r);
            })->sort()->values()->all();
        }

        return $out;
    }

    public function testStepOneChangesNoStoredRow()
    {
        $t = Sql::dayStart(Sql::day(time())) - 2 * 86400 + 22 * 3600;   // two hours at the end of a day
        $lines = $this->traffic($t, 3000);
        $before = $this->storedRows($lines, 0);
        $after = $this->storedRows($lines, 1, $size);
        $this->assertSame($before, $after);
        $this->assertGreaterThan(500, count($before['stat_hop']));
        $this->assertGreaterThan(0, $this->sum('stat_bucket', 'slow'));
        // again: nothing left to do, and nothing changes
        $path = $this->segment(time() - 90000, "#0123456789abcdee\n" . $lines);
        [$p, , $step] = Standby::compact($path, basename($path, '.seg'), 1, time() - 1000);
        $raw = file_get_contents($p);
        $this->assertStringStartsWith("#0123456789abcdee\n#c1\n", $raw);
        $this->assertLessThanOrEqual(strlen($lines) + 23, strlen($raw));
        [$p] = Standby::compact($p, basename($path, '.seg'), 1, time() - 900);
        $this->assertSame($raw, file_get_contents($p));
    }

    public function testStepTwoKeepsWhatIsCounted()
    {
        $t = Sql::dayStart(Sql::day(time())) - 2 * 86400 + 10 * 3600;
        $lines = $this->traffic($t, 4000);
        $sum = function () use ($t) {
            Sql::setState($this->c, 'first_day', (string)Sql::day($t));
            Rollup::maybeRun(null, ['force' => true, 'now' => time()]);
            $rows = [];
            foreach ($this->c->table('stat_hour')->get() as $r) {
                $r = (array)$r;
                $r += \DreamFactory\Core\Statistics\DayCloser::derive($r, str_repeat('k', 32), [1 => 'admin']);
                $rows[] = $r;
            }
            $hours = [];
            foreach ($rows as $r) {
                $hours[$r['hour']] = ($hours[$r['hour']] ?? 0) +
                    \DreamFactory\Core\Statistics\DayFacts::amount('requests', $r);
            }
            ksort($hours);

            return ['views' => \DreamFactory\Core\Statistics\DayFacts::sums($rows), 'hours' => $hours, 'n' => array_sum(array_column($rows, 'n')),
                'bytes' => array_sum(array_column($rows, 'bytes')), 'dur' => array_sum(array_column($rows, 'dur_ms')),
                'errors' => array_sum(array_column($rows, 'n_err')), 'flags' => array_sum(array_map(
                    fn($r) => $r['kind'] === 'e' && ($r['flags'] & LineFormat::FALLBACK_SAMPLED) ? $r['n'] : 0, $rows))];
        };
        $this->storedRows($lines, 0);
        $a = $sum();
        $this->storedRows($lines, 2, $size);
        $b = $sum();
        $this->assertSame(0, $a['flags']);
        $this->assertSame($a['views'], $b['views']);
        $this->assertGreaterThan(100, min($a['views']['requests'], $a['views']['calls'], $a['views']['mcp_tool_calls'],
            $a['views']['internal']));
        foreach (['hours', 'n', 'bytes', 'dur', 'errors'] as $k) {
            $this->assertSame($a[$k], $b[$k], $k);
        }
        $this->assertSame(4000 + 400, $b['flags'], 'every reduced request is known as such');
        $this->assertLessThan(strlen($lines) * 0.75, $size, 'even where nearly every request differs');
    }

    public function testCallsWhoseRequestIsInAnotherFileKeepTheirPairing()
    {
        // the request ends in the next minute, so its file is another one than that of its first call
        $t = time() - 7200;
        $call = fn(int $ts) => $this->line(['ts' => $ts, 'kind' => 'i', 'origin' => 'mcp', 'trace8' => '9f2c01ab',
            'parent_svc' => 8]);
        $a = $this->segment($t, "#0000000000000001\n" . $call($t));
        $b = $this->segment($t + 600, "#0000000000000002\n" . $call($t + 600) . $this->line(['ts' => $t + 600,
            'channel' => 'mcp', 'svc_id' => 8, 'mcp_method' => 'tools/call', 'units' => 1, 'trace8' => '9f2c01ab']));
        foreach ([$a, $b] as $p) {
            $this->assertNotNull(Standby::compact($p, basename($p, '.seg'), 2, time() - 1000));
        }
        Flusher::run();
        Rollup::maybeRun(null, ['force' => true]);
        $this->assertSame(2, $this->sum('stat_hour', 'n', ['kind' => 'i']));
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['kind' => 'e']));
        $this->assertSame(0, $this->rows('stat_hour', ['flags' => LineFormat::HOP_ORPHAN]));
    }

    public function testWithManyUsersTheUserIsGivenUpFirst()
    {
        $t = time() - 90000;
        $lines = '';
        for ($i = 0; $i < Standby::MAX_SETS + 1; $i++) {
            $lines .= $this->line(['ts' => $t, 'user_id' => $i + 1, 'verb' => $i % 2 ? 'GET' : 'POST']);
        }
        $path = $this->segment($t, "#0123456789abcdef\n" . $lines);
        $r = Standby::compact($path, basename($path, '.seg'), 1, time() - 1000);
        $this->assertSame(1, $r[2]);
        $this->assertSame(4, substr_count(file_get_contents($r[0]), "\n"));
        Flusher::run();
        $this->assertSame(Standby::MAX_SETS + 1, $this->sum('stat_bucket', 'n', ['flags' => LineFormat::FALLBACK_SAMPLED]));
        $this->assertSame(0, $this->rows('stat_bucket_ids', ['kind' => 'user']));
        // names from the URL that belong to no service can be of any number, too: they go last
        $lines = '';
        for ($i = 0; $i < Standby::MAX_SETS + 1; $i++) {
            $lines .= $this->line(['ts' => $t, 'svc_id' => 0, 'svc_type' => '', 'svc_name' => 'n' . $i, 'status' => 404,
                'stop' => 'route']);
        }
        $path = $this->segment($t, "#0123456789abcdee\n" . $lines);
        $r = Standby::compact($path, basename($path, '.seg'), 1, time() - 1000);
        $this->assertSame([2, 3], [$r[2], substr_count(file_get_contents($r[0]), "\n")]);
        Flusher::run();
        $this->assertSame(Standby::MAX_SETS + 1, $this->sum('stat_bucket', 'n',
            ['flags' => LineFormat::FALLBACK_SAMPLED | LineFormat::UNRESOLVED_SERVICE]));
    }

    public function testFilesWithoutAnIdStayAsTheyAreAndBadLinesStayBad()
    {
        $t = time() - 90000;
        $path = $this->segment($t, $raw = str_repeat($this->line(['ts' => $t]), 5));
        $this->assertNull(Standby::compact($path, basename($path, '.seg'), 1, time() - 1000));
        $this->assertSame($raw, file_get_contents($path), 'claimed, not changed');
        $this->assertSame(5, Flusher::run()['lines']);
        // two processes started the file: a second id line is no bad line; an incomplete last line stays one
        $path = $this->segment($t, "#0123456789abcdef\n" . $this->line(['ts' => $t]) . "#fedcba9876543210\n" .
            "garbage\n" . $this->line(['ts' => $t]) . substr($this->line(['ts' => $t]), 0, -1));
        Standby::compact($path, basename($path, '.seg'), 2, time() - 1000);
        $rep = Flusher::run();
        $this->assertSame([2 - 1, 2], [$rep['lines'], $rep['bad_lines']]);
        $this->assertSame(7, $this->sum('stat_bucket', 'n'));
    }

    public function testPlacesStayWithinTheirLimitAndGiveUpTheNumberLast()
    {
        // a file system in memory of 200 KB: a limit of 50 KB
        Recorder::$shmSpace = fn() => [204800, 204800];
        Recorder::startHold($this->mem(), 'failed', time());
        Backoff::failed('db', 'db_unavailable');
        $t = time() - 90000;
        $sent = 0;
        for ($i = 0; $i < 12; $i++) {
            $base = $this->inMemory($t + 600 * $i, 0, true);
            file_put_contents($this->mem() . '/' . $base . '.seg', $this->plainTraffic($t + 600 * $i), FILE_APPEND);
            $sent += 220;
        }
        $this->assertGreaterThan(180000, Recorder::sizeOf($this->mem()));
        $rep = Flusher::run();
        $this->assertSame('backoff', $rep['stopped'], 'the database is not needed');
        $this->assertLessThanOrEqual(38400, $used = Recorder::sizeOf($this->mem()));
        $this->assertSame($used, Recorder::used($this->mem(), Recorder::PART_MEMORY));
        $this->assertCount(12, $this->segments($this->mem()));
        $gaps = fn() => array_values(array_filter($this->noted(), fn($n) => $n['c'] === 'gap'));
        $this->assertSame([], $gaps());
        Backoff::succeeded('db');
        Flusher::run(null, ['now' => time() + 200]);
        $this->assertSame($sent, $this->sum('stat_bucket', 'n', ['kind' => 'e']));
        $reduced = $this->sum('stat_bucket', 'n', ['flags' => LineFormat::FALLBACK_SAMPLED]);
        $this->assertGreaterThan(0, $reduced, 'step 2 was needed');
        $this->assertLessThan($sent, $reduced, 'but not for every file');

        // still over the limit: the oldest are counted, noted and removed
        Backoff::failed('db', 'db_unavailable', null, time() + 200);
        Recorder::$shmSpace = fn() => [8192, 8192];
        for ($i = 0; $i < 4; $i++) {
            $base = $this->inMemory($t + 600 * $i, 0, true);
            file_put_contents($this->mem() . '/' . $base . '.seg', $this->plainTraffic($t + 600 * $i), FILE_APPEND);
        }
        Flusher::run(null, ['now' => time() + 200]);
        $left = $this->segments($this->mem());
        $this->assertLessThan(4, count($left));
        $this->assertGreaterThan(0, count($left));
        $this->assertLessThanOrEqual(2048, Recorder::sizeOf($this->mem()));
        $notes = $gaps();
        $this->assertCount(4 - count($left), $notes);
        $this->assertSame(['gap', 'backlog', 210, 10], [$notes[0]['c'], $notes[0]['r'], $notes[0]['n'], $notes[0]['o']]);
        $this->assertGreaterThanOrEqual($t, $notes[0]['f']);
        $this->assertSame($t + 219, $notes[0]['u']);
        // when the note cannot be written nothing is removed
        file_put_contents($this->mem() . '/' . Pauses::FILE, str_repeat("\n", Pauses::MAX_BYTES));
        for ($i = 0; $i < 3; $i++) {
            $base = $this->inMemory($t + 6000 + 600 * $i, 0, true);
            file_put_contents($this->mem() . '/' . $base . '.seg', $this->plainTraffic($t + 600 * $i), FILE_APPEND);
        }
        Flusher::run(null, ['now' => time() + 200]);
        $this->assertCount(count($left) + 3, $this->segments($this->mem()));
    }

    // ---- interruptions --------------------------------------------------------------------------------------------

    public static function steps(): array
    {
        return [['claimed'], ['compacted'], ['copied'], ['moved'], ['lost'], ['noted'], ['stored']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('steps')]
    public function testARunThatEndsBetweenTwoStepsNeitherLosesNorRepeats(string $step)
    {
        $size = ['claimed' => 204800, 'compacted' => 204800, 'lost' => 4096, 'noted' => 4096][$step] ?? 8388608;
        Recorder::$shmSpace = fn() => [$size, $size];
        $t = time() - 90000;
        $sent = 0;
        $now = time();
        for ($round = 0; $round < 6; $round++) {
            for ($i = 0; $i < 2; $i++) {
                $base = $this->inMemory($t + 600 * (2 * $round + $i), 0, true);
                file_put_contents($this->mem() . '/' . $base . '.seg', $this->plainTraffic($t), FILE_APPEND);
                $sent += 220;
            }
            $end = function (string $at) use ($step) {
                if ($at === $step) {
                    throw new \Error('ended');
                }
            };
            Standby::$step = $end;
            Flusher::$beforeStore = null;
            if ($step === 'stored') {
                // committed, but the process ended before the file was removed
                $copies = [];
                Flusher::$afterClaim = function (string $claimed) use (&$copies) {
                    $copies[$claimed] = file_get_contents($claimed);
                };
            }
            try {
                Flusher::run(null, ['now' => $now += 200, 'force' => true]);
            } catch (\Throwable $e) {
                $this->assertSame('ended', $e->getMessage());
            }
            foreach ($copies ?? [] as $path => $raw) {
                file_put_contents($path, $raw);
            }
            RunLock::reset();
            Backoff::succeeded('db');
        }
        Standby::$step = null;
        Flusher::$afterClaim = null;
        Recorder::$shmSpace = fn() => [67108864, 67108864];
        for ($i = 0; $i < 3; $i++) {
            Flusher::run(null, ['now' => $now += Flusher::ADOPT_RETRY, 'force' => true]);
        }
        $this->assertSame([], $this->segments($this->mem()));
        $this->assertSame([], $this->segments($this->store()));
        $gaps = 0;
        foreach ($this->state(Pauses::RECORDING) as $r) {
            $gaps += array_sum(array_column($r['gaps'], 2)) + array_sum(array_column($r['gaps'], 3));
        }
        $this->assertSame($sent, $gaps + $this->sum('stat_bucket', 'n', ['kind' => 'e']));
        $this->assertSame($step === 'lost' || $step === 'noted', $gaps > 0);
        $this->assertSame([], glob($this->mem() . '/.*.tmp'));
    }

    public function testMeasuresOfALineForSeveralRequests()
    {
        $this->assertSame(0, Dims::measuresOf('e', 200, 4, 4, 0, 3999)['slow']);
        $this->assertSame(4, Dims::measuresOf('e', 200, 4, 4, 0, 4000)['slow']);
        $this->assertSame(1, Dims::measuresOf('e', 200, 1, 1, 0, 1000)['slow']);
        $this->assertSame(0, Dims::measuresOf('i', 200, 1, 1, 0, 1000)['slow']);
    }
}
