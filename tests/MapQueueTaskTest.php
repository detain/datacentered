<?php

/**
 * Tasks/map_queue_task.php: the per-host ip/vnc/slice maps, the repairs it makes to
 * the <prefix>_ips tables on the way, and the number of queries it takes.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TestBootstrap.php';
require_once __DIR__.'/RecordingMysqlConnection.php';
require_once __DIR__.'/../Tasks/map_queue_task.php';

/** Answers the task's selects from small in-memory tables. */
final class MapQueueFakeDb extends RecordingMysqlConnection
{
    /** @var array<string,array<int,array<string,mixed>>> */
    public $tables = [
        'vps_masters' => [], 'qs_masters' => [], 'vps' => [], 'quickservers' => [],
        'repeat_invoices' => [], 'vps_ips' => [], 'qs_ips' => [],
    ];

    protected function answer(string $sql, array $binds)
    {
        if (preg_match('/^UPDATE `(\w+)`/i', $sql, $m)) {
            foreach ($this->tables[$m[1]] as &$row) {
                if ($row['ips_ip'] === $binds['ip']) {
                    $row = array_merge($row, array_diff_key($binds, ['ip' => 1]));
                }
            }
            unset($row);

            return 1;
        }
        preg_match('/FROM `(\w+)`/i', $sql, $m);
        $rows = $this->tables[$m[1]];
        if ($m[1] === 'repeat_invoices') {
            // honours a per-service query too, so these cases can be run against the old code
            return array_values(array_filter($rows, static fn (array $r) => $r['repeat_invoices_module'] === $binds['module']
                && $r['repeat_invoices_service'] === ($binds['service'] ?? $r['repeat_invoices_service'])));
        }
        if (isset($binds['server'])) {
            return array_values(array_filter($rows, static fn (array $r) => ($r['vps_server'] ?? $r['qs_server'] ?? null) === $binds['server']));
        }
        if (substr($m[1], -4) === '_ips') {
            // MySQL ignores trailing spaces when it compares these.
            $wanted = array_map('rtrim', $binds);

            return array_values(array_filter($rows, static fn (array $r) => in_array($r['ips_ip'], $wanted, true)));
        }

        return $rows;
    }
}

class MapQueueTaskTest extends TestCase
{
    /** @var MapQueueFakeDb */
    private $db;

    /** @var string */
    private $spillDir;

    /** @var resource */
    private $log;

    /** @var mixed */
    private $previousStream;

    protected function setUp(): void
    {
        $this->db = new MapQueueFakeDb();
        $GLOBALS['worker_db'] = $this->db;
        $this->spillDir = sys_get_temp_dir().'/mapqueue-test-'.bin2hex(random_bytes(6));
        QueueStore::reset();
        QueueStore::setSpillDir($this->spillDir);
        QueueStore::setRedisEnabled(false);
        $this->previousStream = \Workerman\Worker::$outputStream;
        \Workerman\Worker::$outputStream = $this->log = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        \Workerman\Worker::$outputStream = $this->previousStream;
        QueueStore::reset();
        unset($GLOBALS['worker_db']);
        foreach (glob($this->spillDir.'/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->spillDir.'/*') ?: [] as $dir) {
            rmdir($dir);
        }
        @rmdir($this->spillDir);
    }

    private function host(int $id, string $ip, string $prefix = 'vps'): void
    {
        $this->db->tables[$prefix.'_masters'][] = [$prefix.'_id' => $id, $prefix.'_name' => 'host'.$id, $prefix.'_ip' => $ip];
    }

    private function vps(int $id, ?int $server, string $ip): void
    {
        $this->db->tables['vps'][] = ['vps_id' => $id, 'vps_server' => $server, 'vps_vzid' => 'vps'.$id, 'vps_ip' => $ip, 'vps_vnc' => '9.9.9.'.$id, 'vps_slices' => 2];
    }

    private function additionalIp(int $service, string $description, string $module = 'vps'): void
    {
        $this->db->tables['repeat_invoices'][] = ['repeat_invoices_module' => $module, 'repeat_invoices_service' => $service, 'repeat_invoices_description' => $description];
    }

    private function ip(string $ip, int $service, int $used = 1, int $main = 0, string $prefix = 'vps'): void
    {
        $this->db->tables[$prefix.'_ips'][] = ['ips_ip' => $ip, 'ips_used' => $used, 'ips_main' => $main, 'ips_'.$prefix => $service];
    }

    private function logged(): string
    {
        rewind($this->log);

        return (string) stream_get_contents($this->log);
    }

    public function testBuildsEachHostsMaps(): void
    {
        $this->host(1, '10.0.0.1');
        $this->host(2, '10.0.0.2');
        $this->host(3, '10.0.0.3', 'qs');
        $this->vps(10, 1, '1.1.1.10');
        $this->vps(11, 2, '1.1.1.11');
        $this->vps(12, 1, '1.1.1.12');
        $this->vps(13, 99, '1.1.1.13');   // its host gets no map
        $this->vps(14, null, '1.1.1.14'); // no host
        $this->db->tables['quickservers'][] = ['qs_id' => 7, 'qs_server' => 3, 'qs_vzid' => 'qs7', 'qs_ip' => '1.1.2.7', 'qs_vnc' => '9.9.9.7'];
        $this->additionalIp(12, 'Additional IP 2.2.2.2 for VPS 12');
        $this->additionalIp(10, 'Additional IP 2.2.2.3 for VPS 10');
        $this->additionalIp(12, 'Additional IP 2.2.2.1 for VPS 12');
        $this->additionalIp(12, 'additional ip 2.2.2.9 for vps 12'); // MySQL's LIKE lets it through, the regex never did
        $this->additionalIp(13, 'Additional IP 2.2.2.4 for VPS 13');
        $this->additionalIp(7, 'Additional IP 2.2.3.1 for Rapid Deploy Servers 7', 'quickservers');
        $this->ip('2.2.2.1', 12);
        $this->ip('2.2.2.2', 12);
        $this->ip('2.2.2.3', 10);
        $this->ip('2.2.3.1', 7, 1, 0, 'qs');

        map_queue_task([]);

        $this->assertSame([
            'ip' => "1.1.1.10:2.2.2.3\n1.1.1.12:2.2.2.2\n1.1.1.12:2.2.2.1\n",
            'vnc' => "vps10:9.9.9.10\nvps12:9.9.9.12\n",
            'slice' => "vps10:2\nvps12:2\n",
        ], QueueStore::getMap('10.0.0.1'));
        $this->assertSame(['ip' => '', 'vnc' => "vps11:9.9.9.11\n", 'slice' => "vps11:2\n"], QueueStore::getMap('10.0.0.2'));
        $this->assertSame(['ip' => "1.1.2.7:2.2.3.1\n", 'vnc' => "qs7:9.9.9.7\n"], QueueStore::getMap('10.0.0.3'));
        $this->assertSame([], $this->db->callsLike('UPDATE'));
        $this->assertSame('', $this->logged());
    }

    public function testHostWithoutServicesStillGetsAnEmptyMap(): void
    {
        $this->host(1, '10.0.0.1');

        map_queue_task([]);

        $this->assertSame(['ip' => '', 'vnc' => '', 'slice' => ''], QueueStore::getMap('10.0.0.1'));
        $this->assertSame([], $this->db->callsLike('_ips`'), 'no IPs, so no empty IN () list');
    }

    public function testQueryCountDoesNotGrowWithHostsOrServices(): void
    {
        for ($host = 1; $host <= 20; $host++) {
            $this->host($host, '10.0.0.'.$host);
            for ($i = 0; $i < 10; $i++) {
                $id = $host * 100 + $i;
                $this->vps($id, $host, '1.1.'.$host.'.'.$i);
                $this->additionalIp($id, 'Additional IP 2.2.'.$host.'.'.$i.' for VPS '.$id);
                $this->ip('2.2.'.$host.'.'.$i, $id);
            }
        }

        map_queue_task([]);

        // hosts, additional IPs and services per module, and one <prefix>_ips lookup for the vps ones
        $this->assertCount(7, $this->db->calls);
        $this->assertSame(10, substr_count(QueueStore::getMap('10.0.0.20')['ip'], "\n"));
    }

    public function testIpRowsAreLoadedInChunks(): void
    {
        $this->host(1, '10.0.0.1');
        $this->vps(10, 1, '1.1.1.10');
        for ($i = 0; $i < 501; $i++) {
            $ip = '2.2.'.intdiv($i, 250).'.'.($i % 250);
            $this->additionalIp(10, 'Additional IP '.$ip.' for VPS 10');
            $this->ip($ip, 10);
        }

        map_queue_task([]);

        $this->assertSame([500, 1], array_map(static fn (array $c) => count($c['binds']), $this->db->callsLike('FROM `vps_ips`')));
        $this->assertSame('', $this->logged());
    }

    public function testWrongIpRowIsRepaired(): void
    {
        $this->host(1, '10.0.0.1');
        $this->vps(10, 1, '1.1.1.10');
        $this->additionalIp(10, 'Additional IP 2.2.2.1 for VPS 10');
        $this->ip('2.2.2.1', 55, 0, 1);

        map_queue_task([]);

        $updates = $this->db->callsLike('UPDATE `vps_ips`');
        $this->assertCount(1, $updates);
        $this->assertEquals(['ip' => '2.2.2.1', 'ips_used' => 1, 'ips_main' => 0, 'ips_vps' => 10], $updates[0]['binds']);
        $this->assertStringContainsString('Updating vps_ips 2.2.2.1 Changing Used to 1, Changing Main to 0, Changing VPS 55 to 10', $this->logged());
    }

    /** The second service has to see the row as the first one left it, as when each was read from the table. */
    public function testSameIpOnTwoServicesEndsOnTheLastOne(): void
    {
        $this->host(1, '10.0.0.1');
        $this->vps(10, 1, '1.1.1.10');
        $this->vps(11, 1, '1.1.1.11');
        $this->additionalIp(10, 'Additional IP 2.2.2.1 for VPS 10');
        $this->additionalIp(11, 'Additional IP 2.2.2.1 for VPS 11');
        $this->ip('2.2.2.1', 11);

        map_queue_task([]);

        $this->assertSame([10, 11], array_map(static fn (array $c) => $c['binds']['ips_vps'], $this->db->callsLike('UPDATE `vps_ips`')));
        $this->assertSame(11, $this->db->tables['vps_ips'][0]['ips_vps']);
    }

    public function testMissingIpIsLoggedAndKeptInTheMap(): void
    {
        $this->host(1, '10.0.0.1');
        $this->vps(10, 1, '1.1.1.10');
        $this->additionalIp(10, 'Additional IP 2.2.2.1 for VPS 10');

        map_queue_task([]);

        $this->assertSame("1.1.1.10:2.2.2.1\n", QueueStore::getMap('10.0.0.1')['ip']);
        $this->assertStringContainsString('Cannot find IP 2.2.2.1 On Server #1 host1 In vps IPs Table', $this->logged());
        $this->assertSame([], $this->db->callsLike('UPDATE'));
    }

    public function testIpWithATrailingSpaceIsStillFound(): void
    {
        $this->host(1, '10.0.0.1');
        $this->vps(10, 1, '1.1.1.10');
        $this->additionalIp(10, 'Additional IP 2.2.2.1  for VPS 10');
        $this->ip('2.2.2.1', 10);

        map_queue_task([]);

        $this->assertSame("1.1.1.10:2.2.2.1 \n", QueueStore::getMap('10.0.0.1')['ip']);
        $this->assertSame('', $this->logged());
    }
}
