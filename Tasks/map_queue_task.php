<?php

use Workerman\Worker;

require_once __DIR__.'/../Applications/Chat/QueueStore.php';

/**
 * Load the <prefix>_ips rows of a list of IPs, keyed by IP.
 *
 * @param \Workerman\MySQL\Connection $db
 * @param string $prefix 'vps'|'qs'
 * @param array  $ips
 * @return array ip => row; an IP with no row is left out
 */
function map_queue_load_ips($db, string $prefix, array $ips): array
{
    $ipRows = [];
    foreach (array_chunk($ips, 500) as $chunk) {
        $binds = [];
        foreach ($chunk as $idx => $ip) {
            $binds['ip'.$idx] = $ip;
        }
        $rows = $db->select('ips_ip,ips_used,ips_main,ips_'.$prefix)
            ->from($prefix.'_ips')
            ->where('ips_ip in (:'.implode(', :', array_keys($binds)).')')
            ->bindValues($binds)
            ->query();
        foreach ($rows as $row) {
            $ipRows[$row['ips_ip']] = $row;
        }
    }
    return $ipRows;
}

/**
 * Build the ip/vnc/slice map of every vps and qs host.
 *
 * Each table is read once per module and grouped here. It used to be one query
 * per host, per service and per additional IP, about 42,000 a run.
 */
function map_queue_task($args)
{
    /**
    * @var \Workerman\MySQL\Connection
    */
    global $worker_db;
    $hosts = 0;
    //$memcached_start = time();
    foreach (['vps', 'quickservers'] as $module) {
        if ($module == 'vps') {
            $tblname ='VPS';
            $table = 'vps';
            $prefix = 'vps';
            $influx_table = 'bandwidth';
        } else {
            $tblname = 'Rapid Deploy Servers';
            $table = 'quickservers';
            $prefix = 'qs';
            $influx_table = $prefix.'_bandwidth';
        }
        $servers = $worker_db->select($prefix.'_id,'.$prefix.'_name,'.$prefix.'_ip')
            ->from($prefix.'_masters')
            ->where($prefix.'_type != 11')
            ->orderByASC([$prefix.'_id'])
            ->query();
        $serverRows = [];
        foreach ($servers as $server) {
            $serverRows[$server[$prefix.'_id']] = [];
        }
        // service id => its additional IPs. The first LIKE is only there so the
        // description index can be used, the second one is the real match.
        $serviceIps = [];
        $repeatInvoices = $worker_db->select('repeat_invoices_service,repeat_invoices_description')
            ->from('repeat_invoices')
            ->where('repeat_invoices_module= :module and repeat_invoices_deleted=0 and repeat_invoices_description like :any and repeat_invoices_description like concat(:like, repeat_invoices_service)')
            ->bindValues(['module' => $module, 'any' => 'Additional IP %', 'like' => 'Additional IP % for '.$tblname.' '])
            ->orderByASC(['repeat_invoices_id'])
            ->query();
        foreach ($repeatInvoices as $repeatInvoice) {
            $service = $repeatInvoice['repeat_invoices_service'];
            if (preg_match('/^Additional IP (.*) for '.$tblname.' '.$service.'$/', $repeatInvoice['repeat_invoices_description'], $matches)) {
                $serviceIps[$service][] = $matches[1];
            }
        }
        unset($repeatInvoices);
        $rows = $worker_db->select($prefix.'_id,'.$prefix.'_server,'.$prefix.'_vzid,'.$prefix.'_ip,'.$prefix.'_vnc'.($module == 'vps' ? ','.$prefix.'_slices' : ''))
            ->from($table)
            ->where($prefix.'_status= :status')
            ->bindValues(['status' => 'active'])
            ->orderByASC([$prefix.'_id'])
            ->query();
        $ips = [];
        foreach ($rows as $row) {
            if (!isset($serverRows[$row[$prefix.'_server']])) {
                continue; // no host, or a host that gets no map
            }
            $serverRows[$row[$prefix.'_server']][] = $row;
            foreach ($serviceIps[$row[$prefix.'_id']] ?? [] as $ip) {
                $ips[] = $ip;
            }
        }
        unset($rows);
        $ipRows = map_queue_load_ips($worker_db, $prefix, array_values(array_unique($ips)));
        foreach ($servers as $server) {
            $maps = [
                //'slice' => '',
                'ip' => '',
                'vnc' => '',
                //'main' => ''
            ];
            if ($module == 'vps') {
                $maps['slice'] = '';
            }
            foreach ($serverRows[$server[$prefix.'_id']] as $row) {
                if ($module == 'vps') {
                    $maps['slice'] .= $row[$prefix.'_vzid'].':'.$row[$prefix.'_slices'].PHP_EOL;
                }
                $maps['vnc'] .= $row[$prefix.'_vzid'].':'.$row[$prefix.'_vnc'].PHP_EOL;
                //$maps['main'] .= $row[$prefix.'_vzid'].':'.$row[$prefix.'_ip'].PHP_EOL;
                foreach ($serviceIps[$row[$prefix.'_id']] ?? [] as $ip) {
                    $maps['ip'] .= $row[$prefix.'_ip'].':'.$ip.PHP_EOL;
                    if (!isset($ipRows[$ip])) {
                        // Ask MySQL before reporting it missing: its comparison is
                        // looser than an array key (trailing spaces, for one).
                        $ipRows[$ip] = $worker_db->select('ips_ip,ips_used,ips_main,ips_'.$prefix)
                            ->from($prefix.'_ips')
                            ->where('ips_ip = :ip')
                            ->bindValue('ip', $ip)
                            ->row();
                    }
                    $ipRow = $ipRows[$ip];
                    if ($ipRow === false) {
                        Worker::safeEcho('Cannot find IP '.$ip.' On Server #'.$server[$prefix.'_id'].' '.$server[$prefix.'_name'].' In '.$prefix.' IPs Table'.PHP_EOL);
                    } else {
                        $uptext = [];
                        $update_ips = false;
                        if ($ipRow['ips_used'] != 1) {
                            $uptext[] = 'Changing Used to 1';
                        }
                        if ($ipRow['ips_main'] != 0 && $ip != $row[$prefix.'_ip']) {
                            $uptext[] = 'Changing Main to 0';
                        }
                        if ($ipRow['ips_'.$prefix] != $row[$prefix.'_id']) {
                            $uptext[] = "Changing {$tblname} {$ipRow['ips_'.$prefix]} to {$row[$prefix.'_id']}";
                        }
                        if (count($uptext) > 0) {
                            Worker::safeEcho('Updating '.$prefix.'_ips '.$ip.' '.implode(', ', $uptext).PHP_EOL);
                            $worker_db->update($prefix.'_ips')
                                ->cols(['ips_used', 'ips_main', 'ips_'.$prefix])
                                ->where('ips_ip=:ip')
                                ->bindValue('ip', $ip)
                                ->bindValues(['ips_used' => 1, 'ips_main' => 0, 'ips_'.$prefix => $row[$prefix.'_id']])
                                ->query();
                            // The same IP can be on a second service further down.
                            $ipRows[$ip]['ips_used'] = 1;
                            $ipRows[$ip]['ips_main'] = 0;
                            $ipRows[$ip]['ips_'.$prefix] = $row[$prefix.'_id'];
                        }
                    }
                }
            }
            // Redis (when in use) plus an always-on on-disk mirror, so
            // Web/queue.php can still serve the map while Redis is down. Never
            // throws: a dead Redis transport is handled inside QueueStore.
            \QueueStore::setMap((string)$server[$prefix.'_ip'], $maps);
            $hosts++;
        }
        // Long-running worker: drop one module's rows before loading the next.
        unset($servers, $serverRows, $serviceIps, $ips, $ipRows);
    }
    //Worker::safeEcho('map_queue_task finished processing '.$hosts.' after '.(time() - $memcached_start).' seconds'.PHP_EOL);
    return;
}
