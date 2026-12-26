<?php

/**
 * Tasks/memcached_queue_task.php: the server_info write to <prefix>_masters. Every
 * report has to use the same statement, and only changed columns may get a value.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TestBootstrap.php';
require_once __DIR__.'/RecordingMysqlConnection.php';
require_once __DIR__.'/../Tasks/memcached_queue_task.php';

final class MasterUpdateFakeDb extends RecordingMysqlConnection
{
    /** @var array<int,array<string,mixed>> rows handed out one by one by the host lookup */
    public $hostRows = [];

    /** @var array<int,int> affected rows, one per update */
    public $affected = [];

    protected function answer(string $sql, array $binds)
    {
        if (stripos($sql, 'UPDATE') === 0) {
            return array_shift($this->affected) ?? 1;
        }
        if (isset($binds['ip'])) {
            return [count($this->hostRows) > 1 ? array_shift($this->hostRows) : $this->hostRows[0]];
        }

        return [stripos($sql, '`vps_masters`') !== false ? ['vps_ip' => '10.0.0.1'] : ['qs_ip' => '10.0.0.2']];
    }
}

class MemcachedQueueMasterUpdateTest extends TestCase
{
    private const HOST = [
        'vps_id' => 5, 'vps_name' => 'host5', 'vps_hdsize' => 1000.0, 'vps_iowait' => 0.5, 'vps_cpu_mhz' => 2600.0,
        'vps_hdfree' => 400.0, 'vps_load' => 1.0, 'vps_bits' => 64, 'vps_ram' => 64000, 'vps_cpu_model' => 'Xeon',
        'vps_kernel' => '5.15', 'vps_cores' => 16, 'vps_raid_status' => 'OK', 'vps_raid_building' => 0,
        'vps_mounts' => 'sda', 'vps_drive_type' => 'SSD',
    ];

    /** @var MasterUpdateFakeDb */
    private $db;

    /** @var string */
    private $spillDir;

    protected function setUp(): void
    {
        if (!defined('INFLUX_V2')) {
            define('INFLUX_V2', false);
        }
        $this->db = new MasterUpdateFakeDb();
        $this->db->hostRows = [self::HOST];
        $GLOBALS['worker_db'] = $this->db;
        $this->spillDir = sys_get_temp_dir().'/masterupdate-test-'.bin2hex(random_bytes(6));
        QueueStore::reset();
        QueueStore::setSpillDir($this->spillDir);
        QueueStore::setRedisEnabled(false);
    }

    protected function tearDown(): void
    {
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

    private function report(array $info): void
    {
        QueueStore::pushInbound('10.0.0.1', [
            'get' => [],
            'post' => ['action' => 'server_info', 'module' => 'vps', 'servers' => base64_encode(json_encode($info))],
            'ip' => '10.0.0.1',
        ]);
    }

    /** @return array<string,mixed> the bound values that change something */
    private function written(array $call): array
    {
        return array_filter($call['binds'], static fn ($value) => $value !== null);
    }

    public function testDifferentChangesUseTheSameStatement(): void
    {
        $this->report(['hdfree' => 300, 'load' => 9]);
        $this->report(['kernel' => '6.8', 'cpu_usage' => 12.5, 'mem_free' => 5000000]);
        $this->report(['ram' => 128000]);

        memcached_queue_task([]);

        $updates = $this->db->callsLike('UPDATE `vps_masters`');
        $this->assertCount(3, $updates);
        $this->assertCount(1, array_unique(array_column($updates, 'sql')));
        $this->assertEquals(['vps_load' => 9, 'vps_hdfree' => 300], $this->written($updates[0]));
        $this->assertEquals(['vps_kernel' => '6.8', 'vps_ram_free' => 5000000, 'vps_cpu_usage' => 12.5], $this->written($updates[1]));
        $this->assertEquals(['vps_ram' => 128000], $this->written($updates[2]));
    }

    /** zfs_arc_max was looked for under a misspelled name, so it was never stored */
    public function testEveryZfsValueOfAReportIsStored(): void
    {
        $this->report(['zfs_arc_size' => 8000, 'zfs_arc_min' => 1000, 'zfs_arc_max' => 16000, 'zfs_arc_reclaimable' => 7000]);
        $this->report(['load' => 9]);

        memcached_queue_task([]);

        $updates = $this->db->callsLike('UPDATE `vps_masters`');
        $this->assertEquals(['vps_zfs_arc_size' => 8000, 'vps_zfs_arc_min' => 1000, 'vps_zfs_arc_max' => 16000, 'vps_zfs_arc_reclaimable' => 7000], $this->written($updates[0]));
        $this->assertSame($updates[1]['sql'], $updates[0]['sql'], 'zfs_arc_max is part of the one fixed statement');
    }

    public function testUnchangedColumnsKeepTheRowsOwnValue(): void
    {
        $this->report(['hdfree' => 300]);

        memcached_queue_task([]);

        $update = $this->db->callsLike('UPDATE `vps_masters`')[0];
        $this->assertStringEndsWith('WHERE vps_id=5', $update['sql']);
        foreach ($update['binds'] as $col => $value) {
            $this->assertStringContainsString('coalesce(:'.$col.', '.$col.')', $update['sql']);
            $this->assertSame($col === 'vps_hdfree', $value !== null, $col.' must only be bound when it changed');
        }
    }

    public function testUnchangedReportWritesNothing(): void
    {
        $this->report(['hdfree' => 400, 'load' => 1.2, 'kernel' => '5.15', 'cores' => 16]);

        memcached_queue_task([]);

        $this->assertSame([], $this->db->callsLike('UPDATE'));
    }

    public function testZeroAndEmptyValuesAreWritten(): void
    {
        memcached_queue_update_master($this->db, 'qs', 3, ['qs_raid_building' => 0, 'qs_raid_status' => '', 'qs_cpu_steal' => 0.0]);

        $update = $this->db->calls[0];
        $this->assertStringStartsWith('UPDATE `qs_masters` SET', $update['sql']);
        $this->assertSame(['qs_raid_building' => 0, 'qs_raid_status' => '', 'qs_cpu_steal' => 0.0], array_intersect_key($this->written($update), ['qs_raid_building' => 1, 'qs_raid_status' => 1, 'qs_cpu_steal' => 1]));
        $this->assertCount(3, $this->written($update));
    }

    public function testColumnOutsideTheListIsStillWritten(): void
    {
        memcached_queue_update_master($this->db, 'vps', 3, ['vps_new_metric' => 7]);

        $this->assertStringContainsString('= :vps_new_metric', $this->db->calls[0]['sql']);
        $this->assertSame(['vps_new_metric' => 7], $this->written($this->db->calls[0]));
    }

    public function testStaleHostIdIsReloadedAndWrittenAgain(): void
    {
        $this->db->hostRows = [self::HOST, ['vps_id' => 8] + self::HOST];
        $this->db->affected = [0, 1];
        $this->report(['hdfree' => 300]);

        memcached_queue_task([]);

        $updates = $this->db->callsLike('UPDATE `vps_masters`');
        $this->assertCount(2, $updates);
        $this->assertStringEndsWith('WHERE vps_id=5', $updates[0]['sql']);
        $this->assertStringEndsWith('WHERE vps_id=8', $updates[1]['sql']);
        $this->assertEquals(['vps_hdfree' => 300], $this->written($updates[1]));
    }
}
