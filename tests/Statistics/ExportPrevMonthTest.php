<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Commands\Stats;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\Artisan;

/**
 * At the start of a month the export and df:stats status say what to do about the previous month: export its closed
 * days DreamFactory has not acknowledged, or when its last days close.
 */
class ExportPrevMonthTest extends InterimTestCase
{
    private const NOTE = 'December 2026 has 2 closed day(s) DreamFactory has not acknowledged yet. Export them too: ' .
        'php artisan df:stats export --month=2026-12 --sealed --out=<file>';

    private function run2nd(string $action, array $opts = []): array
    {
        Stats::$clock = Sql::dayStart(20270102) + 9 * 3600;
        $code = Artisan::call('df:stats', ['action' => $action] + $opts);

        return [$code, Artisan::output()];
    }

    /** Dec 10 and 11 closed and not acknowledged (the licence report fails); Dec 12 and Jan 1 have stored rows. */
    private function closedNotAcknowledged(): void
    {
        $this->openDays();
        $this->daily = fn(string $plain) => [503, ''];
        $this->closeThrough(self::D1, self::D2);
        $this->bucket([], 20270101, 5);
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => Sql::dayStart(20270110)]));
    }

    public function testTheExportAndTheStatusNameTheClosedDaysToExport()
    {
        $this->closedNotAcknowledged();
        [$code, $out] = $this->run2nd('export', ['--out' => $this->dir . '/jan.json']);
        $this->assertSame(0, $code, $out);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $out))));
        $at = array_keys(array_filter($lines, fn($l) => str_starts_with($l, 'Wrote ')))[0];
        $this->assertSame(self::NOTE, $lines[$at + 1], 'printed first after the line that names the file');
        $this->assertStringContainsString('2026-12-12 (whole day, not closed yet)', $out);
        [$code, $out] = $this->run2nd('status');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('previous month', $out);
        $this->assertStringContainsString('December 2026 has 2 closed day(s) DreamFactory has not acknowledged yet.',
            $out);
        // a past month export names no other month
        [$code, $out] = $this->run2nd('export', ['--month' => '2026-12', '--out' => $this->dir . '/dec.json']);
        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('not acknowledged', $out);
        $this->assertStringContainsString('2 closed day(s) written to', $out);
        $this->assertStringContainsString('December 2026 has 20 day(s) not closed yet (2026-12-12,', $out);
    }

    public function testOnceAcknowledgedTheOpenDaysOfThePreviousMonthAreNamed()
    {
        $this->closedNotAcknowledged();
        Sql::setState($this->c, 'ack:last', Canonical::encode(['ack_day' => self::D2,
            'ack_head' => (string)$this->c->table('stat_chain')->where('day', self::D2)->value('head'),
            'imported_at' => time()]));
        [$code, $out] = $this->run2nd('export', ['--out' => $this->dir . '/jan.json']);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('not acknowledged', $out);
        $this->assertStringContainsString('December 2026 has 20 day(s) not closed yet; the last closes at 2027-01-03 ' .
            '00:00 UTC.', $out);
        [, $out] = $this->run2nd('status');
        $this->assertStringContainsString('December 2026 has 20 day(s) not closed yet', $out);
    }

    public function testTheOfflineHintNamesThisMonthAndThePreviousOne()
    {
        $this->assertStringContainsString('write this month\'s report so far with php artisan df:stats export --sealed ' .
            '--out=<file>', Checkin::OFFLINE_HINT);
        $this->assertStringContainsString('At the start of a month, also export the previous month with ' .
            '--month=YYYY-MM.', Checkin::OFFLINE_HINT);
    }
}
