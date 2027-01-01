<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Commands\Stats;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Statistics;
use DreamFactory\Core\Statistics\Verifier;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * df:stats export of the current month: the closed days exactly as an export of a closed month writes them, and the
 * open days as a signed interim report (format 2); a past month as before (format 1).
 */
class ExportOpenDaysTest extends InterimTestCase
{
    private const KEYS = ['format', 'format_version', 'generated_at', 'period', 'closed', 'open', 'summary'];

    public function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @mkdir($this->dir . '/storage/framework', 0775, true);
            $this->app->useStoragePath($this->dir . '/storage');
        }
    }

    /** df:stats export at $clock: [exit code, output, file contents or null]. */
    private function export(int $clock, array $opts = [], bool $toFile = true): array
    {
        $file = $this->dir . '/export-' . count(glob($this->dir . '/export-*') ?: []) . '.json';
        Stats::$clock = $clock;
        $code = Artisan::call('df:stats', ['action' => 'export'] + $opts + ($toFile ? ['--out' => $file] : []));

        return [$code, Artisan::output(), is_file($file) ? file_get_contents($file) : null];
    }

    /** The bytes of one part of a format 2 file, as written (the file is built by concatenation). */
    private function part(string $json, string $name, ?string $next): string
    {
        $a = strpos($json, ',"' . $name . '":') + strlen($name) + 4;

        return $next === null ? substr($json, $a, -1) : substr($json, $a, strpos($json, ',"' . $next . '":', $a) - $a);
    }

    private function open(string $ct): string
    {
        return sodium_crypto_box_seal_open(base64_decode($ct), $this->boxKp);
    }

    /** The licence report is held back, so no send is due (and none comes first) at the times of these tests. */
    private function holdDaily(int $t): void
    {
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => $t + 30 * 86400]));
    }

    public function testTheDefaultIsTheCurrentMonthWithItsOpenDays()
    {
        $t = $this->openDays();
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(0, $code, $out);
        $this->assertStringStartsWith('{"format":"df-stat-export","format_version":2,"generated_at":' . $t .
            ',"period":{"from":20261201,"to":20261231},"closed":null,"open":{', $json);
        $this->assertStringEndsWith('}', $json);
        $this->assertStringNotContainsString("\n", $json);
        $f = json_decode($json, true);
        $this->assertSame(self::KEYS, array_keys($f));
        $this->assertSame(['closed_days' => 0, 'closed_from' => null, 'closed_to' => null,
            'open_days' => [['day' => self::D3, 'through_hour' => 10], ['day' => self::D2, 'through_hour' => 10],
                ['day' => self::D1, 'through_hour' => 10]], 'open_left_out' => 0, 'open_missing' => null],
            $f['summary']);
        $this->assertSame(Canonical::encode($f['summary']), $this->part($json, 'summary', null));
        // the open part: an interim report, signed with the install key, with the next seq
        $doc = $f['open'];
        $this->assertSame(Canonical::encode($doc), $this->part($json, 'open', 'summary'));
        $this->assertSame(Interim::PAYLOAD, $doc['payload']);
        $this->assertSame(1, $doc['seq']);
        $this->assertSame($t, $doc['generated_at']);
        $this->assertSame([self::D3, self::D2, self::D1], array_column($doc['days'], 'day'));
        $this->assertSame('ok', Verifier::verifyInterim($doc)['status']);
        if (class_exists(\JsonSchema\Validator::class)) {
            $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/interim-v1.schema.json'));
            unset($schema->{'$id'});
            $v = new \JsonSchema\Validator();
            $data = json_decode(Canonical::encode($doc));
            $v->validate($data, $schema);
            $this->assertTrue($v->isValid(), json_encode($v->getErrors()));
        }
        // the seq is reserved; slot, acknowledged totals and the sent copies are left alone; nothing was sent
        $st = Interim::state($this->c);
        $this->assertSame(1, $st['seq']);
        foreach (['prepared', 'slot', 'hashes', 'last_ok_at', 'empty_slot'] as $k) {
            $this->assertArrayNotHasKey($k, $st);
        }
        $this->assertSame([], glob(Interim::copyDir() . '/*/*') ?: []);
        $this->assertSame([], $this->got);
        // the messages
        $file = $this->dir . '/export-0.json';
        $this->assertStringContainsString('Wrote ' . $file . ' (sha256 ' . hash('sha256', $json) . '): December 2026 ' .
            'so far, as of 2026-12-12 12:00 UTC.', $out);
        $this->assertStringContainsString('  Closed days: none yet.', $out);
        $this->assertStringContainsString('  Open days, provisional (never used for licences): 2026-12-12 (requests ' .
            'up to 12:00 UTC, the time of this export), 2026-12-11 (whole day, not closed yet), 2026-12-10 (whole ' .
            'day, not closed yet)', $out);
        $this->assertStringNotContainsString('Open days may be in the previous month.', $out);
        $this->assertStringContainsString('  Each open day closes 48 hours after it ends: the next one, 2026-12-10, ' .
            'closes at 2026-12-13 00:00 UTC.', $out);
        $this->assertStringContainsString('This is the plain form, for reading and php artisan df:stats verify ' .
            '--file=' . $file . '. For DreamFactory, add --sealed.', $out);
        $this->assertStringEndsWith('For a closed month use --month=YYYY-MM.', trim($out));
        // the next regular interim report supersedes it
        $this->assertSame(2, json_decode(Canonical::encode(Interim::build($this->c, $t + 60)['doc']), true)['seq']);
        // --month of the current month is the same
        [$code, , $again] = $this->export($t + 1, ['--month' => '2026-12']);
        $this->assertSame(0, $code);
        $this->assertSame(2, json_decode($again, true)['open']['seq']);
        $this->assertSame([20261201, 20261231], array_values(json_decode($again, true)['period']));
    }

    public function testTheClosedPartIsTheClosedMonthExportByteForByte()
    {
        $this->openDays();
        $this->closeThrough(self::D1, self::D1);
        $t = Sql::dayStart(Sql::nextDay(self::D3)) + 3600;
        $this->holdDaily($t);
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(0, $code, $out);
        $this->assertSame(Canonical::encode(Statistics::report(20261201, 20261231, $t)),
            $this->part($json, 'closed', 'open'));
        $f = json_decode($json, true);
        $this->assertSame([self::D1], array_column($f['closed']['days'], 'day'));
        $this->assertSame([self::D3, self::D2], array_column($f['open']['days'], 'day'));
        $this->assertSame(1, $f['summary']['closed_days']);
        $this->assertSame([self::D1, self::D1], [$f['summary']['closed_from'], $f['summary']['closed_to']]);
        $this->assertSame($f['closed']['env_id'], $f['open']['env_id']);
        $this->assertSame($f['closed']['install_pk'], $f['open']['install_pk']);
        $this->assertStringContainsString('  Closed days: 1 (2026-12-10 to 2026-12-10).', $out);
        $this->assertStringContainsString('2026-12-12 (whole day, not closed yet), 2026-12-11 (whole day', $out);
        // verify --file reads both parts
        $file = $this->dir . '/export-0.json';
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'verify', '--file' => $file]));
        $this->assertMatchesRegularExpression('/^OK: 1 day\(s\), head [0-9a-f]{16}, signature ok; open days 2, ' .
            'signature ok$/', trim(Artisan::output()));
        // a changed open figure fails
        $f['open']['days'][0]['totals']['requests']++;
        file_put_contents($file, json_encode($f));
        $this->assertSame(1, Artisan::call('df:stats', ['action' => 'verify', '--file' => $file]));
        $this->assertStringContainsString('open_signature_invalid', Artisan::output());
        // an open part of another installation beside the closed part is named as such
        $f['open']['days'][0]['totals']['requests']--;
        $f['open']['env_id'] = '00000000-0000-4000-8000-000000000001';
        file_put_contents($file, json_encode($f));
        $this->assertSame(1, Artisan::call('df:stats', ['action' => 'verify', '--file' => $file]));
        $this->assertStringContainsString('open_identity_mismatch', Artisan::output());
        // --from/--to: only the closed day in the range: format 1; an open day in the range: format 2 with that day
        [$code, , $one] = $this->export($t, ['--from' => '2026-12-10', '--to' => '2026-12-10']);
        $this->assertSame(0, $code);
        $this->assertSame(Canonical::encode(Statistics::report(self::D1, self::D1, $t)), $one);
        [$code, , $two] = $this->export($t, ['--from' => '2026-12-11', '--to' => '2026-12-11']);
        $this->assertSame(0, $code);
        $two = json_decode($two, true);
        $this->assertNull($two['closed']);
        $this->assertSame([self::D2], array_column($two['open']['days'], 'day'));
        $this->assertSame(['from' => self::D2, 'to' => self::D2], $two['period']);
    }

    public function testTheSealedFormSealsEachPart()
    {
        $this->openDays();
        $this->closeThrough(self::D1, self::D1);
        $t = Sql::dayStart(Sql::nextDay(self::D3)) + 3600;
        $this->holdDaily($t);
        [$code, $out, $json] = $this->export($t, ['--sealed' => true]);
        $this->assertSame(0, $code, $out);
        $f = json_decode($json, true);
        $this->assertSame(self::KEYS, array_keys($f));
        $this->assertSame(['kid', 'alg', 'ct'], array_keys($f['closed']));
        $this->assertSame(['kid', 'alg', 'ct', 'digest'], array_keys($f['open']));
        $this->assertSame('test-1', $f['closed']['kid']);
        $this->assertSame(Checkin::ALG, $f['open']['alg']);
        // the closed plaintext is the one of a closed month's sealed export
        $this->assertSame(Canonical::encode(Statistics::report(20261201, 20261231, $t)), $this->open($f['closed']['ct']));
        $plain = $this->open($f['open']['ct']);
        $this->assertSame(hash('sha256', $plain), $f['open']['digest']);
        $doc = json_decode($plain, true);
        $this->assertSame('ok', Verifier::verifyInterim($doc)['status']);
        $this->assertSame(Canonical::encode($doc), $plain);
        $this->assertStringContainsString(Checkin::SEND_FILE_HINT, $out);
        $this->assertStringContainsString('The open days are used if DreamFactory receives this file within 26 ' .
            'hours; after that, export again.', $out);
        $this->assertStringNotContainsString('This is the plain form', $out);
        $this->assertSame(1, Artisan::call('df:stats', ['action' => 'verify', '--file' => $this->dir . '/export-0.json']));
        $this->assertStringContainsString('only be opened by its recipient', Artisan::output());
    }

    public function testAPastMonthIsWrittenAsBefore()
    {
        $t = $this->openDays();
        $jan = Sql::dayStart(20270102) + 12 * 3600;
        $this->holdDaily($jan);
        $before = Interim::state($this->c);
        [$code, $out, $json] = $this->export($jan, ['--month' => '2026-12']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(Canonical::encode(Statistics::report(20261201, 20261231, $jan)), $json);
        $this->assertArrayNotHasKey('format', json_decode($json, true));
        $this->assertSame($before, Interim::state($this->c));
        $this->assertStringContainsString('0 closed day(s) written to', $out);
        $this->assertStringContainsString('  December 2026 has 22 day(s) not closed yet (2026-12-10, 2026-12-11,', $out);
        $this->assertStringContainsString('2026-12-31); the last closes at 2027-01-03 00:00 UTC. Export December 2026 ' .
            'again after that for the whole month, or run php artisan df:stats export --sealed for the current ' .
            'figures.', $out);
        $this->assertStringContainsString('  December 2026 has no closed days. DreamFactory cannot use this file.', $out);
        // the month before it is not the previous month: no note about the previous month
        $this->assertStringNotContainsString('not acknowledged', $out);
        // a month after the current one
        [$code, $out] = $this->export($t, ['--month' => '2027-01']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Use a month up to the current one.', $out);
        $this->assertSame(2, $this->export($t, ['--month' => '2026-13'])[0]);
    }

    public function testRequestsOfTheCurrentMinuteAreInTheFile()
    {
        // a request of this minute is still in the segment being written: the export stores it before it reads
        $t = time();
        Sql::setState($this->c, 'first_day', (string)Sql::day($t));
        $this->holdDaily($t);
        $this->segment($t, $this->line(['ts' => $t]));
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(0, $code, $out);
        $f = json_decode($json, true);
        $this->assertSame([Sql::day($t)], array_column($f['open']['days'], 'day'));
        $this->assertSame(1, $f['open']['days'][0]['totals']['requests']);
    }

    public function testADayCloseDueSoonWithNoClosedDaysSaysWhyNothingWasWritten()
    {
        // open days exist but the first day close is due within 10 minutes: no file, and the message says so
        $this->openDays();
        $close = Sql::dayStart(self::D1) + 86400 + 2 * 86400;
        $this->holdDaily($close);
        [$code, $out, $json] = $this->export($close - 60);
        $this->assertSame(1, $code, $out);
        $this->assertNull($json);
        $this->assertStringContainsString('A licence report or day close is due within 10 minutes; export again after it.', $out);
        $this->assertStringContainsString('Nothing was written: December 2026 has no closed days yet, and its open ' .
            'days could not go in the file: another rollup was running or a licence report is due; run the export ' .
            'again in 10 minutes.', $out);
        $this->assertStringNotContainsString('no request is recorded', $out);
    }

    public function testNothingToWrite()
    {
        $t = Sql::dayStart(self::D3) + 12 * 3600;
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(1, $code, $out);
        $this->assertNull($json);
        $this->assertStringContainsString('Nothing to write: no request is recorded for December 2026 yet, and no day ' .
            'is open. Export again after the first requests (php artisan df:stats export --sealed --out=report.json).',
            $out);
        // no installation identity yet
        $this->c->table('stat_state')->where('name', 'env_id')->update(['value' => '']);
        Journal::$mayCreate = false;
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(1, $code);
        $this->assertNull($json);
        $this->assertStringContainsString('No installation identity yet: the first rollup creates it (php artisan ' .
            'df:stats rollup).', $out);
        $this->assertStringContainsString('As root, requests still buffered on this server are left out', $out);
    }

    public function testABusyLeaseStillWritesTheClosedDays()
    {
        $this->openDays();
        $this->closeThrough(self::D1, self::D1);
        $t = Sql::dayStart(Sql::nextDay(self::D3)) + 3600;
        $this->holdDaily($t);
        $before = Interim::state($this->c);
        $this->assertNotNull(Lease::acquire($this->c, $t, 'another-runner'));
        Interim::$exportLeaseWait = 0.0;
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(0, $code, $out);
        $f = json_decode($json, true);
        $this->assertNull($f['open']);
        $this->assertSame('busy', $f['summary']['open_missing']);
        $this->assertSame([], $f['summary']['open_days']);
        $this->assertNotNull($f['closed']);
        $this->assertStringContainsString('  No open days in this file: another rollup was running or a licence ' .
            'report is due; run the export again in 10 minutes.', $out);
        $this->assertSame($before, Interim::state($this->c));
    }

    public function testMoreThanFourOpenDaysAreCountedNotListed()
    {
        for ($d = 20261206; $d <= 20261211; $d++) {
            $this->bucket([], $d, 3);
        }
        Sql::setState($this->c, 'first_day', '20261206');
        $t = Sql::dayStart(20261211) + 6 * 3600;
        $this->holdDaily($t);
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(0, $code, $out);
        $f = json_decode($json, true);
        $this->assertSame([20261211, 20261210, 20261209, 20261208], array_column($f['summary']['open_days'], 'day'));
        $this->assertSame(2, $f['summary']['open_left_out']);
        $this->assertMatchesRegularExpression('/  2 more open day\(s\) could not go in this file; their day close is ' .
            'waiting \([a-z_]+\)\. See php artisan df:stats status\./', $out);
        $this->assertStringContainsString('2026-12-11 (requests up to 06:00 UTC, the time of this export)', $out);
    }

    public function testOpenDaysOfThePreviousMonthAreNamed()
    {
        $this->bucket([], 20261231, 22);
        $this->bucket([], 20270101, 1);
        Sql::setState($this->c, 'first_day', '20261231');
        $t = Sql::dayStart(20270101) + 3 * 3600 + 25 * 60;
        $this->holdDaily($t);
        [$code, $out, $json] = $this->export($t);
        $this->assertSame(0, $code, $out);
        $f = json_decode($json, true);
        $this->assertSame(['from' => 20270101, 'to' => 20270131], $f['period']);
        $this->assertSame([[20270101, 1], [20261231, 22]], array_map(fn($d) => [$d['day'], $d['through_hour']],
            $f['summary']['open_days']));
        $this->assertStringContainsString('January 2027 so far, as of 2027-01-01 03:25 UTC.', $out);
        $this->assertStringContainsString('2027-01-01 (requests up to 03:25 UTC, the time of this export), 2026-12-31 ' .
            '(whole day, not closed yet)', $out);
        $this->assertStringContainsString('  Open days may be in the previous month.', $out);
        $this->assertStringContainsString('December 2026 has 1 day(s) not closed yet; the last closes at 2027-01-03 ' .
            '00:00 UTC.', $out);
    }

    public function testWithoutAFileTheMessagesGoToStandardError()
    {
        $t = $this->openDays();
        $out = new class extends BufferedOutput implements ConsoleOutputInterface {
            public ?OutputInterface $err = null;

            public function getErrorOutput(): OutputInterface
            {
                return $this->err ??= new BufferedOutput();
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->err = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException('not used');
            }
        };
        Stats::$clock = $t;
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'export'], $out));
        $json = $out->fetch();
        $f = json_decode(trim($json), true);
        $this->assertIsArray($f, $json);
        $this->assertSame('df-stat-export', $f['format']);
        $err = $out->getErrorOutput()->fetch();
        $this->assertStringContainsString('Wrote standard output (sha256 ' . hash('sha256', trim($json)) . ')', $err);
        $this->assertStringContainsString('--file=<file>. For DreamFactory, add --sealed.', $err);
    }
}
