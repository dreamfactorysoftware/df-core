<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\Config;

class ConfigTest extends StatsTestCase
{
    public function testEveryAccessorHasItsDefaultWhenTheStatsBlockIsMissing()
    {
        // a configuration cached before the block existed
        $df = config('df');
        unset($df['stats']);
        $this->setConfig(['df' => $df]);
        $this->assertNull(config('df.stats'));

        $this->assertTrue(Config::enabled());
        $this->assertSame('unspecified', Config::environment());
        $this->assertSame(storage_path('framework/stats'), Config::path());
        $this->assertTrue(Config::journal());
        $this->assertSame(storage_path('framework/stats-journal'), Config::journalPath());
        $this->assertSame('auto', Config::inlineFlush());
        $this->assertSame('', Config::internalBaseUrl());
        $this->assertSame(64, Config::segmentCapMb());
        $this->assertSame(400, Config::retentionDays());
        $this->assertFalse(Config::checkinEnabled());
        $this->assertSame('', Config::checkinUrl());
        $this->assertSame('', Config::checkinProxy());
        $this->assertSame(Config::REPORT_KEYS, Config::checkinKeys());
        $this->assertSame(Config::ACK_KEYS, Config::ackKeys());
    }

    public function testShippedConfigMatchesTheLiteralDefaults()
    {
        $shipped = require __DIR__ . '/../../config/df.php';
        $s = $shipped['stats'];
        $this->assertTrue((bool)$s['enabled']);
        $this->assertSame('unspecified', $s['environment']);
        $this->assertSame('auto', $s['inline_flush']);
        $this->assertEquals(64, $s['segment_cap_mb']);
        $this->assertEquals(400, $s['retention_days']);
        $this->assertFalse((bool)$s['checkin']['enabled']);
        $this->assertSame('', $s['checkin']['url']);
        $this->assertSame(Config::REPORT_KEYS, $s['checkin']['keys']);
        $this->assertSame(Config::ACK_KEYS, $s['checkin']['ack_keys']);
    }

    public function testValuesAreParsedAndBounded()
    {
        $this->setConfig(['df.stats.enabled' => 'false', 'df.stats.environment' => 'Production',
            'df.stats.inline_flush' => 'sometimes', 'df.stats.retention_days' => 30, 'df.stats.segment_cap_mb' => '0',
            'df.stats.checkin.enabled' => 'yes']);
        $this->assertFalse(Config::enabled());
        $this->assertSame('production', Config::environment());
        $this->assertSame('auto', Config::inlineFlush());
        $this->assertSame(400, Config::retentionDays());
        $this->assertSame(1, Config::segmentCapMb());
        $this->assertTrue(Config::checkinEnabled());
        $this->setConfig(['df.stats.environment' => 'staging']);
        $this->assertSame('non-production', Config::environment());
        $this->assertSame('staging', Config::environmentAlias());
        $this->setConfig(['df.stats.environment' => 'blue team']);
        $this->assertSame('unspecified', Config::environment());
        $this->assertSame('other', Config::environmentAlias());
    }

    public function testEnvironmentAliases()
    {
        $cases = [
            ''               => ['unspecified', ''],
            'unspecified'    => ['unspecified', ''],
            'production'     => ['production', ''],
            ' PROD '         => ['production', 'prod'],
            'prd'            => ['production', 'prd'],
            'Live'           => ['production', 'live'],
            'dr'             => ['production', 'dr'],
            'standby'        => ['production', 'standby'],
            'non-production' => ['non-production', ''],
            'Non_Production' => ['non-production', ''],
            'nonprod'        => ['non-production', 'nonprod'],
            'dev'            => ['non-production', 'dev'],
            'UAT'            => ['non-production', 'uat'],
            'pre-prod'       => ['non-production', 'preprod'],
            'training'       => ['non-production', 'training'],
            'lab'            => ['non-production', 'lab'],
            'trial'          => ['non-production', 'trial'],
            'acme-prod-eu'   => ['unspecified', 'other'],
        ];
        foreach ($cases as $value => $expected) {
            $this->assertSame($expected, Config::declaration((string)$value), (string)$value);
        }
    }

    public function testOnlyATrueValueOrNoValueKeepsStatisticsOn()
    {
        foreach (['disabled', 'none', 'off', 'no', '0', 'false', 'flase', false, 0] as $off) {
            $this->setConfig(['df.stats.enabled' => $off]);
            $this->assertFalse(Config::enabled(), var_export($off, true));
        }
        foreach ([null, '', 'true', 'TRUE', '1', 'yes', 'on', true, 1] as $on) {
            $this->setConfig(['df.stats.enabled' => $on]);
            $this->assertTrue(Config::enabled(), var_export($on, true));
        }
    }

    public function testPathsResolveAgainstTheInstallRoot()
    {
        $this->assertSame('/var/df/stats', Config::resolveDir('/var/df/stats/', 'framework/stats'));
        $this->assertSame('C:\\df\\stats', Config::resolveDir('C:\\df\\stats\\', 'framework/stats'));
        $this->assertSame('D:/df', Config::resolveDir('D:/df', 'framework/stats'));
        $this->assertSame('\\\\server\\share\\stats', Config::resolveDir('\\\\server\\share\\stats', 'x'));
        $this->assertSame(base_path('storage/custom'), Config::resolveDir('storage/custom', 'framework/stats'));
        $this->assertSame(storage_path('framework/stats'), Config::resolveDir('', 'framework/stats'));
    }
}
