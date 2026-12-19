<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Recorder;

class LineFormatTest extends StatsTestCase
{
    private function sample(): array
    {
        return [
            'v' => 1, 'ts' => 1766102400, 'kind' => 'e', 'channel' => 'api', 'origin' => 'ext', 'svc_id' => 7,
            'svc_name' => 'db', 'svc_type' => 'mysql', 'verb' => 'GET', 'status' => 200, 'stop' => 'service',
            'cache' => 1, 'requestor' => 1, 'app_id' => 3, 'role_id' => 2, 'user_id' => 5, 'admin' => 0,
            'agent_id' => 9, 'mcp_method' => 'tools/call', 'tool' => 'get_tables', 'outcome' => 'ok', 'n' => 1,
            'bytes' => 5321, 'dur_ms' => 41, 'flags' => 24, 'units' => 3, 'trace8' => '9f2c01ab', 'parent_svc' => 12,
        ];
    }

    public function testAllTwentyEightFieldsRoundTrip()
    {
        $r = $this->sample();
        $this->assertCount(LineFormat::FIELD_COUNT, LineFormat::FIELDS);
        $this->assertSame(LineFormat::FIELDS, array_keys($r));
        $line = LineFormat::encode($r);
        $this->assertStringEndsWith("\n", $line);
        $this->assertSame(27, substr_count($line, "\t"));
        $this->assertSame($r, LineFormat::decode($line));
    }

    public function testRecorderPositionsMatchTheFieldList()
    {
        $strings = [];
        foreach (LineFormat::FIELDS as $i => $k) {
            if (isset(LineFormat::STRINGS[$k])) {
                $strings[$i] = LineFormat::STRINGS[$k];
            }
        }
        $this->assertSame($strings, Recorder::LINE_STRINGS);
        // the recorder's positional encoding is the same line as the named one
        $r = $this->sample();
        $this->assertSame(LineFormat::encode($r), Recorder::line(array_values($r)));
        $r['svc_name'] = "a\tb\n" . str_repeat('x', 80);
        $r['verb'] = 'VERYLONGMETHOD';
        $this->assertSame(LineFormat::encode($r), Recorder::line(array_values($r)));
        $this->assertSame(64, strlen(LineFormat::decode(Recorder::line(array_values($r)))['svc_name']));
    }

    public function testEveryFieldIsEitherAStringOrAnInteger()
    {
        $all = array_merge(array_keys(LineFormat::STRINGS), LineFormat::INTS);
        sort($all);
        $fields = LineFormat::FIELDS;
        sort($fields);
        $this->assertSame($fields, $all);
        $this->assertSame(LineFormat::FIELDS, array_keys(LineFormat::DEFAULTS));
    }

    public function testNonNumericValuesInIntegerFieldsBecomeZero()
    {
        $d = LineFormat::decode(LineFormat::encode(['status' => 'abc', 'cache' => true, 'bytes' => '12', 'n' => [1]]));
        $this->assertSame([0, 1, 12, 0], [$d['status'], $d['cache'], $d['bytes'], $d['n']]);
        $d = LineFormat::decode(LineFormat::encode(['svc_name' => ['x'], 'extra' => 'ignored']));
        $this->assertSame('', $d['svc_name']);
    }

    public function testMissingFieldsTakeDefaults()
    {
        $d = LineFormat::decode(LineFormat::encode(['ts' => 5, 'svc_name' => 'x']));
        $this->assertSame(5, $d['ts']);
        $this->assertSame('x', $d['svc_name']);
        $this->assertSame(1, $d['n']);
        $this->assertSame('', $d['tool']);
    }

    public function testTabsAndLineBreaksAreRemovedFromStrings()
    {
        $r = $this->sample();
        $r['svc_name'] = "d\tb\r\nx";
        $r['tool'] = "a\nb";
        $line = LineFormat::encode($r);
        $this->assertSame(1, substr_count($line, "\n"));
        $this->assertSame(27, substr_count($line, "\t"));
        $d = LineFormat::decode($line);
        $this->assertSame('dbx', $d['svc_name']);
        $this->assertSame('ab', $d['tool']);
    }

    public function testStringsAreTruncatedWithoutSplittingCharacters()
    {
        $r = $this->sample();
        $r['svc_name'] = str_repeat('a', 63) . 'é';  // 65 bytes
        $r['tool'] = str_repeat('t', 200);
        $d = LineFormat::decode(LineFormat::encode($r));
        $this->assertSame(str_repeat('a', 63), $d['svc_name']);
        $this->assertSame(64, strlen($d['tool']));
        $this->assertSame(1, preg_match('//u', $d['svc_name']));
    }

    public function testBadLinesAreRejected()
    {
        $line = rtrim(LineFormat::encode($this->sample()), "\n");
        $parts = explode("\t", $line);
        $this->assertNull(LineFormat::decode(implode("\t", array_slice($parts, 0, 27))), 'too few fields');
        $this->assertNull(LineFormat::decode($line . "\textra"), 'too many fields');
        $bad = $parts;
        $bad[0] = '2';
        $this->assertNull(LineFormat::decode(implode("\t", $bad)), 'unknown version');
        $bad = $parts;
        $bad[9] = '20x';
        $this->assertNull(LineFormat::decode(implode("\t", $bad)), 'non-integer status');
        $bad = $parts;
        $bad[6] = str_repeat('n', 65);
        $this->assertNull(LineFormat::decode(implode("\t", $bad)), 'over-long name');
        $this->assertNull(LineFormat::decode(''));
        $this->assertNull(LineFormat::decode("garbage\n"));
    }

    public function testUnresolvedNamesKeepOnlyTheSafeCharacterSet()
    {
        $this->assertSame('mydb', LineFormat::unresolvedName('MyDB'));
        $this->assertSame('a.b-c_d', LineFormat::unresolvedName("a.b-c_d\t"));
        $this->assertSame('dbname', LineFormat::unresolvedName('db name!'));
        $this->assertSame(64, strlen(LineFormat::unresolvedName(str_repeat('x', 100))));
        $this->assertSame('', LineFormat::unresolvedName(null));
    }
}
