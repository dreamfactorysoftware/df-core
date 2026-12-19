<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Verifier;

class JournalVerifierTest extends StatsClosedTestCase
{
    private function threeDays(): void
    {
        foreach ([20261201, 20261202, 20261203] as $d) {
            $this->stageDay($d);
        }
        $rep = $this->closeThrough(20261201, 20261203);
        $this->assertSame([20261201, 20261202, 20261203], $rep['closed']);
        $this->assertSame('on', $rep['journal']);
    }

    private function verify(): array
    {
        return Verifier::verify($this->c);
    }

    private function codes(array $r): array
    {
        return array_map(fn($p) => $p['day'] . ':' . $p['code'], $r['problems']);
    }

    public function testJournalHoldsEveryClosedDay()
    {
        $this->threeDays();
        $file = $this->journalDir . '/journal-202612.jsonl';
        $this->assertFileExists($file);
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $this->assertCount(3, $lines);
        $e = json_decode($lines[1], true);
        $chain = (array)$this->c->table('stat_chain')->where('day', 20261202)->first();
        $this->assertSame($chain['head'], $e['head']);
        $this->assertSame($chain['digest'], Canonical::digest($e['doc']));
        $this->assertSame($chain['head'], Canonical::head($e['prev_head'], $e['digest']));
        $this->assertStringNotContainsString('hidden_db_name', $lines[1]);
        $this->assertStringNotContainsString('hidden_type', $lines[1]);
        $this->assertSame('on', Sql::state($this->c, Journal::STATUS));
        $this->assertSame('20261203', Sql::state($this->c, Journal::LAST_DAY));
        $r = $this->verify();
        $this->assertSame('ok', $r['status'], json_encode($r));
        $this->assertSame(3, $r['days']);
        $this->assertSame('on', $r['journal']);
    }

    public function testRootConsoleRunLeavesTheJournalPending()
    {
        Journal::$mayCreate = false;
        $this->stageDay(20261201);
        $rep = $this->closeThrough(20261201, 20261201);
        $this->assertSame('pending', $rep['journal']);
        $this->assertDirectoryDoesNotExist($this->journalDir);
        $this->assertSame('pending', Sql::state($this->c, Journal::STATUS));
        // the quality block of the next day records the status
        $this->stageDay(20261202);
        $this->closeThrough(20261201, 20261202);
        $q = json_decode((string)$this->c->table('stat_chain')->where('day', 20261202)->value('quality'), true);
        $this->assertSame('pending', $q['journal']);
        // a later run that may create files appends the missing days
        Journal::$mayCreate = true;
        $rep = $this->closeThrough(20261201, 20261202);
        $this->assertSame('on', $rep['journal']);
        $this->assertCount(2, Journal::entries());
        // an existing file is appended to even by a run that may not create files
        Journal::$mayCreate = false;
        $this->stageDay(20261203);
        $this->assertSame('on', $this->closeThrough(20261201, 20261203)['journal']);
        $this->assertCount(3, Journal::entries());
    }

    public function testJournalIsOutsideEveryLocalFileServiceRoot()
    {
        $schema = $this->c->getSchemaBuilder();
        $schema->create('file_service_config', function ($t) {
            $t->integer('service_id');
            $t->string('container')->nullable();
        });
        $this->c->table('service')->insert(['id' => 20, 'name' => 'logs', 'type' => 'local_file']);
        $this->c->table('service')->insert(['id' => 21, 'name' => 'rootish', 'type' => 'local_file']);
        $this->c->table('file_service_config')->insert(['service_id' => 6, 'container' => 'app']);
        $this->c->table('file_service_config')->insert(['service_id' => 20, 'container' => 'logs']);
        $this->c->table('file_service_config')->insert(['service_id' => 21, 'container' => '']);
        $roots = Journal::fileServiceRoots($this->c);
        $storage = rtrim((string)(config('df.storage_path') ?: storage_path()), '/');
        $this->assertSame($storage . '/app', $roots[6]);
        $this->assertSame($storage . '/logs', $roots[20]);
        $this->assertSame($storage . '/app', $roots[21]);
        // the default journal location is outside all of them
        $this->setConfig(['df.stats.journal_path' => '']);
        $this->assertSame([], Journal::exposedBy(Journal::dir(), $roots));
        // a file service pointed at storage/framework would expose it
        $this->c->table('service')->insert(['id' => 22, 'name' => 'bad', 'type' => 'local_file']);
        $this->c->table('file_service_config')->insert(['service_id' => 22, 'container' => 'framework']);
        $this->assertSame([22], Journal::exposedBy(Journal::dir(), Journal::fileServiceRoots($this->c)));
        $this->assertSame([22], Journal::exposedBy($storage . '/framework/../framework/stats-journal',
            Journal::fileServiceRoots($this->c)));
    }

    public function testEditedRowIsDetected()
    {
        $this->threeDays();
        $id = $this->c->table('stat_day')->where('day', 20261202)->orderBy('id')->value('id');
        $this->c->table('stat_day')->where('id', $id)->update(['n' => 999]);
        $this->assertSame(['20261202:digest_mismatch'], $this->codes($this->verify()));
    }

    public function testDeletedDayIsDetected()
    {
        $this->threeDays();
        $this->c->table('stat_chain')->where('day', 20261202)->delete();
        $codes = $this->codes(Verifier::verify($this->c, ['journal' => false]));
        $this->assertContains('20261202:day_missing', $codes);
        $this->assertContains('20261203:chain_broken', $codes);
        // and the journal still has it
        $this->assertContains('20261202:chain_day_missing', $this->codes($this->verify()));
    }

    public function testWrongMacIsDetected()
    {
        $this->threeDays();
        $this->c->table('stat_chain')->where('day', 20261202)->update(['mac' => str_repeat('0', 64)]);
        $this->assertSame(['20261202:mac_mismatch'], $this->codes(Verifier::verify($this->c, ['journal' => false])));
    }

    public function testApplicationKeyChangeIsReportedNotFailed()
    {
        $this->stageDay(20261201);
        $this->stageDay(20261202);
        $this->closeThrough(20261201, 20261202);
        config(['app.key' => 'base64:' . base64_encode(str_repeat("\x02", 32))]);
        Keys::reset();
        $this->stageDay(20261203);
        $this->closeThrough(20261201, 20261203);
        $r = $this->verify();
        $this->assertSame('ok', $r['status'], json_encode($r));
        $this->assertSame([['day' => 20261203, 'code' => 'mac_key_changed']], $r['warnings']);
    }

    public function testJournalMismatchIsDetected()
    {
        $this->threeDays();
        $file = $this->journalDir . '/journal-202612.jsonl';
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $e = json_decode($lines[2], true);
        $e['head'] = str_repeat('a', 64);
        $lines[2] = Canonical::encode($e);
        file_put_contents($file, implode("\n", $lines) . "\n");
        $r = $this->verify();
        $this->assertSame(['20261203:journal_mismatch'], $this->codes($r));
        $this->assertSame('mismatch', $r['journal']);
        // the next close records the mismatch in its quality block
        $this->stageDay(20261204);
        $this->closeThrough(20261201, 20261204);
        $this->assertSame('mismatch', Sql::state($this->c, Journal::STATUS));
        $this->stageDay(20261205);
        $this->closeThrough(20261201, 20261205);
        $q = json_decode((string)$this->c->table('stat_chain')->where('day', 20261205)->value('quality'), true);
        $this->assertSame('mismatch', $q['journal']);
    }

    public function testRebuildFromJournal()
    {
        $this->threeDays();
        $before = $this->verify();
        // damaged rows of day 2, a lost chain row and rows of day 3
        $this->c->table('stat_day')->where('day', 20261202)->delete();
        $this->c->table('stat_chain')->where('day', 20261203)->delete();
        $this->c->table('stat_day')->where('day', 20261203)->delete();
        $this->c->table('stat_snapshot')->delete();
        $this->assertSame('mismatch', $this->verify()['status']);
        $lease = Lease::acquire($this->c, time());
        $dry = Verifier::rebuild($lease, true);
        $this->assertSame([20261202], $dry['restored_rows']);
        $this->assertSame([20261203], $dry['restored_chain']);
        $this->assertSame(0, $this->rows('stat_day', ['day' => 20261202]));
        $rep = Verifier::rebuild($lease, false);
        $this->assertSame([20261202], $rep['restored_rows']);
        $this->assertSame([20261203], $rep['restored_chain']);
        $after = $this->verify();
        $this->assertSame('ok', $after['status'], json_encode($after));
        $this->assertSame($before['head'], $after['head']);
        // restored rows carry the export form; the views still count them
        $f = json_decode((string)$this->c->table('stat_chain')->where('day', 20261202)->value('day_facts'), true);
        $rows = array_map(fn($r) => (array)$r, $this->c->table('stat_day')->where('day', 20261202)->get()->all());
        $this->assertSame($f['sum']['requests'], \DreamFactory\Core\Statistics\Report::totals($rows,
            ['requests'])['requests']);
        // days that verify are never changed
        $again = Verifier::rebuild($lease, false);
        $this->assertSame([], $again['restored_rows']);
        $this->assertSame([], $again['restored_chain']);
    }

    public function testRebuildNeverOverwritesADayThatVerifies()
    {
        $this->threeDays();
        // a journal line that differs from a verifying day is not used
        $file = $this->journalDir . '/journal-202612.jsonl';
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $e = json_decode($lines[0], true);
        $e['doc']['rows'][0][21] += 5;   // n of the first row
        $e['digest'] = Canonical::digest($e['doc']);
        $e['head'] = Canonical::head($e['prev_head'], $e['digest']);
        $lines[0] = Canonical::encode($e);
        file_put_contents($file, implode("\n", $lines) . "\n");
        $rep = Verifier::rebuild(Lease::acquire($this->c, time()), false);
        $this->assertSame('stored_day_verifies', $rep['skipped'][20261201]);
        $this->assertSame('ok', Verifier::verify($this->c, ['journal' => false])['status']);
    }

    public function testAppendNeverWaitsForTheJournalFile()
    {
        $file = Journal::file(20261201);
        @mkdir(dirname($file), 0775, true);
        touch($file);
        $fh = fopen($file, 'rb');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $t = microtime(true);
            $this->assertSame('pending', Journal::append(20261201, '{"day":20261201}'));
            $this->assertLessThan(0.05, microtime(true) - $t);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertSame('on', Journal::append(20261201, '{"day":20261201}'));
    }
}
