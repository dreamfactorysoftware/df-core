<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Pauses;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Standby;

class FlusherTest extends StatsDbTestCase
{
    private function files(?string $key = null): array
    {
        $dir = $this->nodeDir($key);

        // dot files are the node's control files (claim time, run lock, backoff state, log throttle)
        return is_dir($dir) ? array_values(array_filter(scandir($dir), fn($f) => $f[0] !== '.')) : [];
    }

    public function testClosedSegmentIsClaimedStoredAndRemoved()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]) . $this->line(['ts' => $t, 'status' => 404]) .
            $this->line(['ts' => $t]));
        $rep = Flusher::run();
        $this->assertNull($rep['stopped']);
        $this->assertSame(1, $rep['segments']);
        $this->assertSame(3, $rep['lines']);
        $this->assertSame([], $this->files());
        $this->assertSame(1, $this->rows('stat_segment'));
        $this->assertSame(2, $this->rows('stat_bucket'));
        $this->assertSame(3, $this->sum('stat_bucket', 'n'));
        $b = (array)$this->c->table('stat_bucket')->where('status', 200)->first();
        $this->assertSame(Sql::day($t), (int)$b['day']);
        $this->assertSame((int)gmdate('G', $t), (int)$b['hour']);
        $this->assertSame('db', $b['service_name']);
        $this->assertSame(2, (int)$b['n']);
        $node = (array)$this->c->table('stat_node')->first();
        $this->assertSame(NodeIdentity::key(), $node['node_key']);
        $this->assertSame($t, (int)$node['last_seen']);
        $this->assertSame((int)$node['id'], (int)$b['node_id']);
        // staged distinct ids: app, role, user, service, node, node per hour
        $kinds = $this->c->table('stat_bucket_ids')->orderBy('kind')->pluck('kind')->all();
        $this->assertSame(['app', 'node', 'node_h', 'role', 'service', 'user'], $kinds);
    }

    public function testOpenSegmentIsLeftAloneUnlessCurrentIsRequested()
    {
        $now = time();
        $this->segment($now, $this->line(['ts' => $now]));
        $rep = Flusher::run(null, ['force' => true]);
        $this->assertSame(0, $rep['segments']);
        $this->assertCount(1, $this->files());

        $rep = Flusher::run(null, ['current' => true, 'wait_ms' => 0]);
        $this->assertSame(1, $rep['segments']);
        // the successor of a claimed open segment starts with its id line
        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{16}\n$/',
            file_get_contents($this->nodeDir() . '/' . $files[0]));
    }

    public function testSegmentIsClosedOnceANewerNameIsWrittenWhateverThePeriod()
    {
        // a web node writing 60 s segments, read by a process that assumes 300 s
        $now = time();
        $dir = $this->nodeDir();
        @mkdir($dir, 0775, true);
        $offset = hexdec(substr(NodeIdentity::key(), 0, 4)) % 60;
        $older = $dir . '/' . SegmentWriter::segmentName($now - 60, $offset, 60) . '.seg';
        $current = $dir . '/' . SegmentWriter::segmentName($now, $offset, 60) . '.seg';
        file_put_contents($older, $this->line(['ts' => $now - 60]));
        touch($older, $now - 30);
        file_put_contents($current, $this->line(['ts' => $now]));
        $rep = Flusher::run(null, ['force' => true, 'now' => $now]);
        $this->assertSame(1, $rep['segments']);
        $this->assertSame([basename($current)], $this->files());
    }

    public function testWriterAfterClaimLandsInANewSegment()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        Flusher::$afterClaim = function (string $claimed, string $original) use ($t) {
            // a request that finishes now with the same segment name
            file_put_contents($original, $this->line(['ts' => $t, 'verb' => 'POST']), FILE_APPEND);
            $this->assertFileExists($claimed);
        };
        $rep = Flusher::run();
        $this->assertSame(1, $rep['segments']);
        $this->assertSame(1, $this->rows('stat_bucket'));
        $this->assertCount(1, $this->files());   // the new .seg
        Flusher::$afterClaim = null;
        $rep = Flusher::run();
        $this->assertSame(1, $rep['segments']);
        $this->assertSame(2, $this->rows('stat_bucket'));
        $this->assertSame(2, $this->rows('stat_segment'));
    }

    public function testCrashAfterCommitBeforeUnlinkIsRecognised()
    {
        $t = time() - 3600;
        $content = $this->line(['ts' => $t]) . $this->line(['ts' => $t, 'verb' => 'PUT']);
        $path = $this->segment($t, $content);
        Flusher::run();
        $this->assertSame(2, $this->sum('stat_bucket', 'n'));
        // same file again, as if the unlink after commit had not happened
        file_put_contents($path, $content);
        $rep = Flusher::run();
        $this->assertSame(0, $rep['segments']);
        $this->assertSame(1, $rep['duplicates']);
        $this->assertSame(2, $this->sum('stat_bucket', 'n'));
        $this->assertSame([], $this->files());
    }

    public function testAStoredFileIsRecognisedByItsIdWhateverItsContent()
    {
        $t = time() - 3600;
        $id = "#0123456789abcdef\n";
        $lines = $this->line(['ts' => $t]) . $this->line(['ts' => $t]) . $this->line(['ts' => $t, 'verb' => 'PUT']);
        $path = $this->segment($t, $id . $lines);
        $this->assertSame(1, Flusher::run()['segments']);
        $this->assertSame(sha1(rtrim($id)), $this->c->table('stat_segment')->value('sha1'));
        // the file could not be removed after the commit, and was compacted before the next attempt
        $this->c->table('stat_segment')->update(['ingested_at' => 1000]);
        file_put_contents($path, $id . $lines);
        [$claimed] = Standby::compact($path, basename($path, '.seg'), 1, time() - 1000);
        $this->assertSame(4, substr_count(file_get_contents($claimed), "\n"), 'id, step and two sets of facts');
        $rep = Flusher::run();
        $this->assertSame([0, 1], [$rep['segments'], $rep['duplicates']]);
        $this->assertSame(3, $this->sum('stat_bucket', 'n'));
        $this->assertSame([], $this->files());
        // and the row that recognises it is kept as long as the file turns up
        $this->assertGreaterThanOrEqual(time() - 5, (int)$this->c->table('stat_segment')->value('ingested_at'));
        // the same content under another id is another file
        file_put_contents($path, "#fedcba9876543210\n" . $lines);
        $this->assertSame(1, Flusher::run()['segments']);
        $this->assertSame(6, $this->sum('stat_bucket', 'n'));
    }

    public function testInterruptedClaimIsRecoveredOnlyWhenOld()
    {
        $t = time() - 3600;
        $dir = $this->nodeDir();
        @mkdir($dir, 0775, true);
        $name = SegmentWriter::segmentName($t, NodeIdentity::offset(), SegmentWriter::period());
        file_put_contents($dir . '/' . $name . '.' . (time() - 10) . '-abcd.ing', $this->line(['ts' => $t]));
        $rep = Flusher::run(null, ['force' => true]);
        $this->assertSame(0, $rep['segments']);   // probably still being stored by another run
        rename($dir . '/' . $name . '.' . (time() - 10) . '-abcd.ing', $dir . '/' . $name . '.' . ($t + 600) . '-abcd.ing');
        $rep = Flusher::run();
        $this->assertSame(1, $rep['segments']);
        $this->assertSame($name, $this->c->table('stat_segment')->value('name'));
        $this->assertSame([], $this->files());
    }

    public function testSegmentsOfTheSameHourAreStoredInOneBatch()
    {
        $base = intdiv(time() - 3 * 3600, 3600) * 3600 + 120;
        $p = [];
        foreach ([0, 600, 1200] as $i => $d) {
            $p[] = $this->segment($base + $d, $this->line(['ts' => $base + $d]));
        }
        $this->segment($base + 3600, $this->line(['ts' => $base + 3600]));   // next hour
        $rep = Flusher::run();
        $this->assertSame(4, $rep['segments'], json_encode($rep) . json_encode($this->files()));
        $batches = $this->c->table('stat_segment')->orderBy('id')->pluck('batch_id')->all();
        $this->assertSame(1, count(array_unique(array_slice($batches, 0, 3))));
        $this->assertNotSame($batches[0], $batches[3]);
        // one bucket row for the three segments of the first hour
        $this->assertSame(2, $this->rows('stat_bucket'));
        $this->assertSame(3, (int)$this->c->table('stat_bucket')->min('n') + 2);
    }

    public function testSegmentSpanningAnHourBoundaryGivesOneBucketPerHour()
    {
        $h = intdiv(time() - 7200, 3600) * 3600;
        $this->segment($h - 30, $this->line(['ts' => $h - 1]) . $this->line(['ts' => $h + 1]) .
            $this->line(['ts' => $h + 2]));
        $rep = Flusher::run();
        $this->assertSame(1, $rep['segments']);
        $this->assertSame(2, $this->rows('stat_bucket'));
        $this->assertSame(2, (int)$this->c->table('stat_bucket')->where('hour', (int)gmdate('G', $h))->value('n'));
    }

    public function testPoisonSegmentBecomesBadAfterThreeFailures()
    {
        $t = time() - 7200;
        $bad = $this->segment($t, $this->line(['ts' => $t]));
        $good = $this->segment($t + 1800, $this->line(['ts' => $t + 1800]));
        $badName = basename($bad, '.seg');
        Flusher::$beforeStore = function (array $names) use ($badName) {
            if (in_array($badName, $names, true)) {
                throw new \RuntimeException('cannot store');
            }
        };
        $rep = Flusher::run();
        // the younger segment of the same hour is not blocked: the batch is retried file by file
        $this->assertSame(1, $rep['segments']);
        $this->assertNull($rep['stopped']);
        $this->assertSame('1', file_get_contents($this->nodeDir() . '/' . $badName . '.try'));
        for ($i = 1; $i < 3; $i++) {
            // a failure counts only when another file was stored after it
            $this->forceRecovery();
            $this->segment($t + 1800 + 300 * $i, $this->line(['ts' => $t + 1800 + 300 * $i]));
            $rep = Flusher::run();
        }
        $this->assertSame(1, $rep['bad']);
        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^' . $badName . '\.\d+\.bad$/', $files[0]);
        $this->assertSame(1, (int)$this->c->table('stat_node')->value('bad_segments'));

        // it is tried again once a day: one failed attempt puts it aside again
        $rep = Flusher::run(null, ['now' => time() + 3600]);
        $this->assertSame([0, 0], [$rep['segments'], $rep['bad']]);
        $this->segment(time() - 3600, $this->line(['ts' => time() - 3600]));
        $rep = Flusher::run(null, ['now' => time() + Flusher::RETRY_BAD + 10]);
        $this->assertSame([1, 1], [$rep['segments'], $rep['bad']]);
        $this->assertCount(1, $this->files());
        // and when the cause is gone it is stored
        Flusher::$beforeStore = null;
        $rep = Flusher::run(null, ['now' => time() + 2 * Flusher::RETRY_BAD + 20]);
        $this->assertSame(1, $rep['segments']);
        $this->assertSame([], $this->files());
        $this->assertSame(5, $this->sum('stat_bucket', 'n'));
    }

    public function testADatabaseThatRefusesEveryFileIsAtFaultNotTheFiles()
    {
        $t = time() - 7200;
        for ($i = 0; $i < 4; $i++) {
            $this->segment($t + 600 * $i, $this->line(['ts' => $t + 600 * $i]));
        }
        $tried = 0;
        Flusher::$beforeStore = function (array $names) use (&$tried) {
            $tried += count($names) === 1 ? 1 : 0;
            throw new \RuntimeException('INSERT command denied');
        };
        for ($i = 0; $i < 6; $i++) {
            $rep = Flusher::run(null, ['ignore_backoff' => true]);
            $this->assertSame('error', $rep['stopped']);
            $this->assertSame(0, $rep['bad']);
            $this->forceRecovery();
        }
        $this->assertSame(12, $tried, 'two files are enough to tell');
        $this->assertNotNull(\DreamFactory\Core\Statistics\Backoff::active('db'));
        $this->assertCount(4, $this->files(), 'no .bad and no count of tries');
        // one file that fails at the end of a run may be the database as well
        Flusher::$beforeStore = null;
        Flusher::run(null, ['ignore_backoff' => true]);
        $this->assertSame(4, $this->sum('stat_bucket', 'n'));
        $this->segment($t, $this->line(['ts' => $t]));
        Flusher::$beforeStore = fn() => throw new \RuntimeException('INSERT command denied');
        $this->assertSame('error', Flusher::run()['stopped']);
        $this->assertCount(1, $this->files());
    }

    public function testABadFileIsCountedAsAGapBeforeItIsRemoved()
    {
        $t = time() - 15 * 86400;
        $bad = $this->segment($t, "#0123456789abcdef\n" . $this->line(['ts' => $t]) . $this->line(['ts' => $t + 9]) .
            $this->line(['ts' => $t + 5, 'origin' => 'scheduler']) . "broken\n");
        rename($bad, $to = substr($bad, 0, -4) . '.' . (time() - 600) . '.bad');
        touch($to, $t);
        Flusher::run();
        $this->assertSame([], $this->files());
        $this->assertSame(0, $this->rows('stat_bucket'));
        $note = json_decode((string)file_get_contents($this->mem() . '/' . Pauses::FILE) ?: '{}', true);
        $this->assertSame(['gap', 'unreadable', $t, $t + 9, 2, 1], [$note['c'], $note['r'], $note['f'], $note['u'],
            $note['n'], $note['o']]);
    }

    public function testEntriesWithASegmentNameThatAreNotFilesAreLeftAlone()
    {
        $t = time() - 7200;
        $good = $this->segment($t, $this->line(['ts' => $t]));
        $dir = dirname($good);
        $name = substr(basename($good), 0, 12);
        mkdir($dir . '/' . ($name - 1) . '.seg');
        symlink($good, $dir . '/' . ($name - 2) . '.seg');
        mkdir($dir . '/' . ($name - 3) . '.1700000000-abcd.ing');
        $rep = Flusher::run();
        $this->assertNull($rep['stopped']);
        $this->assertSame(1, $rep['segments']);
        $this->assertSame(1, $rep['lines']);
        $this->assertSame(1, $this->sum('stat_bucket', 'n'));
        $this->assertDirectoryExists($dir . '/' . ($name - 1) . '.seg');
        $this->assertTrue(is_link($dir . '/' . ($name - 2) . '.seg'));
        $this->assertDirectoryExists($dir . '/' . ($name - 3) . '.1700000000-abcd.ing');
        $this->assertNull(\DreamFactory\Core\Statistics\Backoff::active('db', time()));
    }

    public function testAFileThatCannotBeReadCountsAsAFailedTryAndTheOthersAreStored()
    {
        $t = time() - 7200;
        $bad = $this->segment($t, $this->line(['ts' => $t]));
        $this->segment($t + 1800, $this->line(['ts' => $t + 1800]) . $this->line(['ts' => $t + 1800]));
        $badName = basename($bad, '.seg');
        Flusher::$lock = function ($fh) use ($badName) {
            if (str_contains(stream_get_meta_data($fh)['uri'], '/' . $badName . '.')) {
                throw new \ErrorException('fread(): Read of 8192 bytes failed with errno=5 Input/output error');
            }

            return flock($fh, LOCK_EX | LOCK_NB);
        };
        $rep = Flusher::run();
        $this->assertNull($rep['stopped']);
        $this->assertSame(1, $rep['segments']);
        $this->assertSame(2, $this->sum('stat_bucket', 'n'));
        $this->assertSame('1', file_get_contents($this->nodeDir() . '/' . $badName . '.try'));
        $this->assertNull(\DreamFactory\Core\Statistics\Backoff::active('db', time()));
        $this->forceRecovery();
        Flusher::run();
        $this->forceRecovery();
        $rep = Flusher::run();
        $this->assertSame(1, $rep['bad']);
        $this->assertMatchesRegularExpression('/^' . $badName . '\.\d+\.bad$/', $this->files()[0]);
    }

    /** Makes claimed (.ing) files old enough to be recovered. */
    private function forceRecovery(): void
    {
        foreach ($this->files() as $f) {
            if (preg_match('/^(.+)\.(\d+)-([0-9a-f]{4})\.ing$/', $f, $m)) {
                rename($this->nodeDir() . '/' . $f, $this->nodeDir() . '/' . $m[1] . '.' . ((int)$m[2] - 1000) . '-' .
                    $m[3] . '.ing');
            }
        }
    }

    public function testFilesDoNotExpireByAge()
    {
        // the database was away for 20 days
        for ($d = 20; $d > 0; $d--) {
            $t = time() - $d * 86400;
            $this->segment($t, $this->line(['ts' => $t]));
        }
        $rep = Flusher::run();
        $this->assertSame(20, $rep['segments']);
        $this->assertSame([], $this->files());
        $this->assertSame(20, $this->sum('stat_bucket', 'n'));
        $this->assertSame(0, (int)$this->c->table('stat_node')->value('stale_segments'));
    }

    public function testOrphanDirectoryIsAdoptedUnderItsOwnNodeKey()
    {
        $other = 'abcdef0123456789';
        $t = time() - 7200;
        $p = $this->segment($t, $this->line(['ts' => $t]) . $this->line(['ts' => $t]), $other);
        touch($p, time() - 3600);
        touch(dirname($p), time() - 3600);
        $rep = Flusher::run();
        $this->assertSame(1, $rep['adopted']);
        $this->assertSame(2, $this->sum('stat_bucket', 'n'));
        $node = (array)$this->c->table('stat_node')->where('node_key', $other)->first();
        $this->assertSame(1, (int)$node['adopted_segments']);
        $this->assertSame((int)$node['id'], (int)$this->c->table('stat_bucket')->value('node_id'));
        $this->assertDirectoryDoesNotExist($this->dir . '/' . $other);
        $this->assertSame([], glob($this->dir . '/' . $other . '.adopt.*'));
    }

    public function testActiveOrAlreadyAdoptedDirectoriesAreNotTaken()
    {
        $t = time() - 7200;
        $this->segment($t, $this->line(['ts' => $t]), 'abcdef0123456789');   // fresh mtime: still active
        @mkdir($this->dir . '/1111222233334444.adopt.9999888877776666', 0775, true);
        file_put_contents($this->dir . '/1111222233334444.adopt.9999888877776666/x.seg', 'x');
        $rep = Flusher::run();
        $this->assertSame(0, $rep['adopted']);
        $this->assertDirectoryExists($this->dir . '/abcdef0123456789');
        $this->assertDirectoryExists($this->dir . '/1111222233334444.adopt.9999888877776666');
        // 'all' drains every node directory
        $rep = Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $this->assertSame(1, $rep['segments']);
    }

    public function testServiceNamesAreResolvedAndUnknownNamesDropped()
    {
        $t = time() - 3600;
        $this->segment($t,
            $this->line(['ts' => $t, 'svc_id' => 0, 'svc_name' => 'pg', 'svc_type' => '']) .
            $this->line(['ts' => $t, 'svc_id' => 0, 'svc_name' => 'no_such_service', 'svc_type' => '',
                         'stop' => 'route', 'status' => 404]) .
            $this->line(['ts' => $t, 'svc_id' => 5, 'svc_name' => 'renamed-in-url', 'svc_type' => '']));
        Flusher::run();
        $pg = (array)$this->c->table('stat_bucket')->where('service_id', 7)->first();
        $this->assertSame('pg', $pg['service_name']);
        $this->assertSame('pgsql', $pg['service_type']);
        $u = (array)$this->c->table('stat_bucket')->where('status', 404)->first();
        $this->assertSame(0, (int)$u['service_id']);
        $this->assertSame('', $u['service_name']);
        $this->assertSame(LineFormat::UNRESOLVED_SERVICE, (int)$u['flags']);
        $this->assertSame('db', $this->c->table('stat_bucket')->where('service_id', 5)->value('service_name'));
        $this->assertSame(0, $this->rows('stat_bucket', ['service_name' => 'no_such_service']));
    }

    public function testToolNamesAreKeptOnlyWhenTheServiceHasThem()
    {
        Names::registerToolResolver(fn(int $id) => $id === 8 ? ['get_tables', 'query'] : []);
        $t = time() - 3600;
        $mcp = ['ts' => $t, 'channel' => 'mcp', 'svc_id' => 8, 'svc_name' => 'mcp1', 'svc_type' => 'mcp',
                'mcp_method' => 'tools/call', 'outcome' => 'ok', 'verb' => 'POST'];
        $this->segment($t, $this->line(['tool' => 'get_tables'] + $mcp) . $this->line(['tool' => 'drop_all'] + $mcp));
        Flusher::run();
        $tools = $this->c->table('stat_bucket')->orderBy('tool')->pluck('tool')->all();
        $this->assertSame(['get_tables', '~unknown'], $tools);
        $this->assertSame(1, $this->rows('stat_bucket_ids', ['kind' => 'tool']));
    }

    public function testHopLinesAreStagedSeparately()
    {
        $t = time() - 3600;
        $this->segment($t,
            $this->line(['ts' => $t, 'channel' => 'mcp', 'svc_id' => 8, 'trace8' => '9f2c01ab', 'units' => 2]) .
            $this->line(['ts' => $t, 'kind' => 'i', 'origin' => 'mcp', 'trace8' => '9f2c01ab', 'parent_svc' => 8]) .
            $this->line(['ts' => $t, 'kind' => 'i', 'origin' => 'script']));
        Flusher::run();
        // entry and script inner call in buckets; the hop-marked inner call only in stat_hop
        $this->assertSame(2, $this->rows('stat_bucket'));
        $this->assertSame(0, $this->rows('stat_bucket', ['origin' => 'mcp']));
        $e = (array)$this->c->table('stat_hop')->where('role', 'e')->first();
        $this->assertSame(2, (int)$e['units']);
        $i = (array)$this->c->table('stat_hop')->where('role', 'i')->first();
        $this->assertSame('mcp', $i['origin']);
        $this->assertSame(8, (int)$i['parent_svc']);
        $this->assertSame($t, (int)$i['ts']);
    }

    public function testMalformedLinesAreCountedNotStored()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]) . "garbage\n" . "1\t2\n" . substr($this->line(['ts' => $t]), 0, 20));
        $rep = Flusher::run();
        $this->assertSame(3, $rep['bad_lines']);
        $this->assertSame(3, (int)$this->c->table('stat_segment')->value('bad_lines'));
        $this->assertSame(1, $this->sum('stat_bucket', 'n'));
    }

    public function testThresholdAppliesUnlessForced()
    {
        // one closed segment that is not yet 5 minutes past its end: wait for more (php-fpm policy)
        $p = SegmentWriter::period();
        $off = NodeIdentity::offset();
        $start = intdiv(time() - 2 * $p - $off, $p) * $p + $off;   // exact start of a past segment
        $this->segment($start, $this->line(['ts' => $start]));
        $rep = Flusher::run(new Budget(500, 2097152), ['now' => $start + $p + Flusher::GRACE + 10]);
        $this->assertSame(0, $rep['segments']);
        $rep = Flusher::run(null, ['now' => $start + $p + Flusher::MIN_AGE]);
        $this->assertSame(1, $rep['segments']);
    }

    public function testMissingTablesStopTheRunAndKeepTheFiles()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $this->c->getSchemaBuilder()->drop('stat_bucket');
        $rep = Flusher::run();
        $this->assertSame('tables_missing', $rep['stopped']);
        $this->assertCount(1, $this->files());
    }

    public function testClaimedFileStaysLockedUntilItIsRemoved()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $locked = null;
        Flusher::$beforeStore = function () use (&$locked) {
            foreach (glob($this->nodeDir() . '/*.ing') as $f) {
                $fh = fopen($f, 'ab');
                $locked = !flock($fh, LOCK_EX | LOCK_NB);
                fclose($fh);
            }
        };
        $rep = Flusher::run();
        Flusher::$beforeStore = null;
        $this->assertTrue($locked);
        $this->assertSame(1, $rep['segments']);
        $this->assertSame([], $this->files());
    }

    public function testFlusherSkipsAFileAWriterStillHoldsInsteadOfWaiting()
    {
        $t = time() - 3600;
        $path = $this->segment($t, $this->line(['ts' => $t]));
        // a writer that opened the file before the claim and has not finished
        $fh = fopen($path, 'ab');
        $this->assertTrue(flock($fh, LOCK_SH | LOCK_NB));
        try {
            $start = microtime(true);
            $rep = Flusher::run();
            $this->assertLessThan(1.0, microtime(true) - $start);
            $this->assertSame(1, $rep['locked']);
            $this->assertSame(0, $rep['segments']);
            $this->assertSame(0, $this->rows('stat_segment'));
            $this->assertCount(1, glob($this->nodeDir() . '/*.ing'));
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        // taken again once the claim is old enough
        $rep = Flusher::run(null, ['now' => time() + Flusher::ING_RECOVER_AFTER + 1]);
        $this->assertSame(1, $rep['segments']);
        $this->assertSame([], $this->files());
    }

    public function testRecoveredClaimIsClaimedAgainAndAConcurrentStoreCountsAsStored()
    {
        $t = time() - 3600;
        $dir = $this->nodeDir();
        @mkdir($dir, 0775, true);
        $name = SegmentWriter::segmentName($t, hexdec(substr(NodeIdentity::key(), 0, 4)) % 60, SegmentWriter::period());
        $content = $this->line(['ts' => $t]);
        $old = $dir . '/' . $name . '.' . ($t + 600) . '-abcd.ing';
        file_put_contents($old, $content);
        $seen = [];
        Flusher::$afterClaim = function (string $claimed) use (&$seen) {
            $seen[] = $claimed;
        };
        // another run committed the same file between the check and the insert, which fails on the unique key
        $calls = 0;
        Flusher::$beforeStore = function () use (&$calls, $name, $content) {
            if (++$calls > 1) {
                $this->c->table('stat_segment')->insert(['node_id' => $this->c->table('stat_node')->value('id'),
                    'name' => $name, 'sha1' => sha1($content), 'ingested_at' => time()]);

                return;
            }
            throw new \RuntimeException('UNIQUE constraint failed: stat_segment.node_id, stat_segment.name');
        };
        $rep = Flusher::run();
        Flusher::$beforeStore = null;
        Flusher::$afterClaim = null;
        $this->assertCount(1, $seen);
        $this->assertNotSame($old, $seen[0]);
        $this->assertFileDoesNotExist($old);
        $this->assertSame(0, $rep['bad']);
        $this->assertSame(1, $rep['duplicates']);
        $this->assertSame([], $this->files());
        $this->assertFileDoesNotExist($dir . '/' . $name . '.try');
    }

    public function testABufferDirectoryOnAFullFileSystemCountsAsNotWritable()
    {
        $dir = $this->nodeDir();
        @mkdir($dir, 0775, true);
        $this->assertTrue(Flusher::writableDir($this->dir));
        Flusher::$freeSpace = fn(string $d) => Flusher::MIN_FREE_BYTES - 1;
        $this->assertFalse(Flusher::writableDir($this->dir));
        $this->mem();
        $this->assertTrue(Flusher::storageOk(), 'with a private directory the hold decides');
        $this->assertSame('memory', \DreamFactory\Core\Statistics\Report::storage($this->c, time())['this_node']);
        Recorder::startHold($this->mem(), 'failed', time());
        $this->assertFalse(Flusher::storageOk());
        $this->noMemory();
        $this->assertFalse(Flusher::storageOk());
        $this->assertSame('none', \DreamFactory\Core\Statistics\Report::storage($this->c, time())['this_node']);
        // free space that cannot be read does not count as full
        Flusher::$freeSpace = fn(string $d) => false;
        $this->assertTrue(Flusher::writableDir($this->dir));
        Flusher::$freeSpace = fn(string $d) => Flusher::MIN_FREE_BYTES;
        $this->assertTrue(Flusher::writableDir($this->dir));
    }

    public function testRootRunCreatesNoFiles()
    {
        Flusher::$noNewFiles = true;
        $t = time() - 7200;
        $bad = $this->segment($t, $this->line(['ts' => $t]));
        Flusher::$beforeStore = function () {
            throw new \RuntimeException('cannot store');
        };
        Flusher::run();
        $this->assertFileDoesNotExist($this->nodeDir() . '/' . basename($bad, '.seg') . '.try');
        $this->assertFileDoesNotExist($this->nodeDir() . '/' . Flusher::CLAIM_FILE);
    }

    public function testSegmentWithFiveHundredDimensions()
    {
        $t = time() - 3600;
        $lines = '';
        for ($i = 0; $i < 500; $i++) {
            $lines .= $this->line(['ts' => $t, 'status' => 200 + ($i % 100), 'app_id' => 100 + intdiv($i, 100)]);
        }
        $this->segment($t, $lines);
        Flusher::run();
        $this->assertSame(500, $this->rows('stat_bucket'));
    }
}
