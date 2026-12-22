<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\NodeIdentity;

/**
 * Install type and CPU limit of a node, read from a directory of fake system files.
 */
class NodeIdentityTest extends StatsDbTestCase
{
    private function fakeRoot(array $files, array $dirs = []): string
    {
        $root = $this->dir . '/root-' . bin2hex(random_bytes(3));
        foreach ($dirs as $d) {
            mkdir($root . $d, 0775, true);
        }
        foreach ($files as $path => $content) {
            @mkdir(dirname($root . $path), 0775, true);
            file_put_contents($root . $path, $content);
        }
        NodeIdentity::$root = $root;

        return $root;
    }

    public function testInstallTypeChecksKubernetesBeforeDocker()
    {
        $os = strtolower(PHP_OS_FAMILY);
        $this->fakeRoot(['/.dockerenv' => ''], [NodeIdentity::K8S_DIR]);
        $this->assertSame('kubernetes', NodeIdentity::installType());
        $this->fakeRoot(['/.dockerenv' => '']);
        $this->assertSame('docker', NodeIdentity::installType());
        $this->fakeRoot(['/run/.containerenv' => '']);
        $this->assertSame('docker', NodeIdentity::installType());
        // a pod without the service account directory: only the hourly (deep) check reads the mount table
        $this->fakeRoot(['/.dockerenv' => '', '/proc/self/mountinfo' =>
            "812 790 0:61 / /etc/hosts rw - ext4 /dev/sda1 rw\n" .
            "813 790 0:62 /var/lib/kubelet/pods/0f3c/volumes/kubernetes.io~empty-dir/storage /opt/dreamfactory/storage rw - ext4 /dev/sda1 rw\n"]);
        $this->assertSame('docker', NodeIdentity::installType());
        $this->assertSame('kubernetes', NodeIdentity::installType(true));
        $this->fakeRoot(['/proc/self/mountinfo' => "22 1 8:1 / / rw - ext4 /dev/sda1 rw\n"]);
        $this->assertSame(PHP_OS_FAMILY === 'Windows' ? 'windows' : $os, NodeIdentity::installType(true));
    }

    public function testCpuQuotaOnlyWhereALimitIsSet()
    {
        $this->fakeRoot(['/sys/fs/cgroup/cpu.max' => "200000 100000\n"]);
        $this->assertSame(2.0, NodeIdentity::cpuQuota());
        $this->assertSame(2.0, NodeIdentity::cpuCount());
        $this->fakeRoot(['/sys/fs/cgroup/cpu.max' => "max 100000\n", '/proc/cpuinfo' => "processor\t: 0\nprocessor\t: 1\n" .
            "processor\t: 2\n"]);
        $this->assertNull(NodeIdentity::cpuQuota());
        $this->assertSame(3.0, NodeIdentity::cpuCount());
        $this->fakeRoot(['/sys/fs/cgroup/cpu/cpu.cfs_quota_us' => "50000\n", '/sys/fs/cgroup/cpu/cpu.cfs_period_us' => "100000\n"]);
        $this->assertSame(0.5, NodeIdentity::cpuQuota());
        $this->fakeRoot(['/sys/fs/cgroup/cpu,cpuacct/cpu.cfs_quota_us' => "-1\n",
            '/sys/fs/cgroup/cpu,cpuacct/cpu.cfs_period_us' => "100000\n"]);
        $this->assertNull(NodeIdentity::cpuQuota());
        $this->fakeRoot([]);
        $this->assertNull(NodeIdentity::cpuQuota());
    }

    public function testConsoleKeepsTheInstallTypeTheWebServerReported()
    {
        $key = NodeIdentity::key();
        $this->c->table('stat_node')->insert(['node_key' => $key, 'install' => 'kubernetes', 'sapi' => 'fpm-fcgi',
            'first_seen' => 1]);
        $this->fakeRoot(['/.dockerenv' => '']);
        $this->assertSame('cli', PHP_SAPI);
        $id = Flusher::nodeId($this->c, $key, time(), true, 0);
        $row = (array)$this->c->table('stat_node')->where('id', $id)->first();
        $this->assertSame(['kubernetes', 'fpm-fcgi'], [$row['install'], $row['sapi']]);
        // a node first seen by the console gets the console's view
        $this->c->table('stat_node')->delete();
        Flusher::reset();
        $id = Flusher::nodeId($this->c, $key, time(), true, 0);
        $this->assertSame('docker', $this->c->table('stat_node')->where('id', $id)->value('install'));
    }
}
