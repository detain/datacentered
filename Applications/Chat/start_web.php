<?php

use Workerman\Worker;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;
use Workerman\Connection\TcpConnection;
use GatewayWorker\Gateway;
use GatewayWorker\BusinessWorker;

$GLOBALS['LAST_DB_HOST'] = true;
$context = [																						// Certificate is best to apply for a certificate
    'ssl' => [																						// use the absolute/full paths
        //'local_cert' => '/etc/apache2/interserver.net.crt',							// can also be a crt file
        //'local_pk' => '/etc/apache2/interserver.net.key',
        //'cafile' => '/etc/apache2/AlphaSSL.root.crt',
        'local_cert' => '/etc/letsencrypt/live/mynew.interserver.net/fullchain.pem',
        'local_pk' => '/etc/letsencrypt/live/mynew.interserver.net/privkey.pem',
        'verify_peer' => false,
        'verify_peer_name' => false,
    ]
];
$GLOBALS['disable_db_queries'] = true;
$web = new Worker('http://0.0.0.0:55151', $context);
$web->name	 = 'WebServer';
$web->count = 5; // WebServer number of processes
//$web->transport = 'ssl';

define('WEBROOT', realpath(__DIR__.'/../../Web'));

$web->onMessage = function (TcpConnection $connection, Request $request) {
    global $_GET, $_POST;
    $remoteAddr = $connection->getRemoteAddress();
    // Handle IPv6 addresses like [::1]:55151 or fe80::1:55151
    if (strpos($remoteAddr, '[') !== false) {
        // IPv6 format: [address]:port
        preg_match('/\[([^\]]+)\]:?(\d+)?/', $remoteAddr, $matches);
        $_SERVER['REMOTE_ADDR'] = $matches[1] ?? $remoteAddr;
    } else {
        // IPv4 format: address:port
        $parts = explode(':', $remoteAddr);
        $_SERVER['REMOTE_ADDR'] = $parts[0];
    }
    $_GET = $request->get();
    $_POST = $request->post();
    $path = $request->path();
    if ($path === '/') {
        $connection->send(exec_php_file(WEBROOT.'/index.html'));
        return;
    }
    $file = realpath(WEBROOT. $path);
    if (false === $file) {
        $connection->send(new Response(404, [], '<h3>404 Not Found</h3>'));
        return;
    }
    // Security check! Very important!!!
    if (strpos($file, WEBROOT) !== 0) {
        $connection->send(new Response(400));
        return;
    }
    if (\pathinfo($file, PATHINFO_EXTENSION) === 'php') {
        $connection->send(exec_php_file($file));
        return;
    }
    if (!empty($if_modified_since = $request->header('if-modified-since'))) {
        // Check 304.
        $info = \stat($file);
        $modified_time = $info ? \gmdate('D, d M Y H:i:s', $info['mtime']) . ' GMT' : '';
        if ($modified_time === $if_modified_since) {
            $connection->send(new Response(304));
            return;
        }
    }
    $connection->send((new Response())->withFile($file));
};

function exec_php_file($file)
{
    global $request;
    \ob_start();
    // Try to include php file.
    try {
        include $file;
    } catch (\Throwable $e) {
        echo $e;
    }
    return \ob_get_clean();
}

if (!defined('GLOBAL_START')) { // If it is not started in the root directory, run the runAll method
    Worker::runAll();
}

$web->onWorkerStart = function ($worker) {
    global $memcache, $redis;
    global $mysql_db, $zone_db;
    include_once '/home/my/include/config/config.settings.php';
    if (USE_REDIS === true) {
        try {
            $redis = new \Redis();
            if ($redis->connect(REDIS_HOST, REDIS_PORT, 2)) {
                //$redis->auth(REDIS_PASS);
            }
        } catch (\Exception $e) {
            Worker::safeEcho('Caught Exception #'.$e->getCode().':'.$e->getMessage().' on '.__LINE__.'@'.__FILE__);
            // REVIEW-FIX: null the handle, matching start_task.php and
            // Events::createRedisConnection(). \Redis::connect() THROWS on refusal
            // rather than returning false, so without this the global keeps a
            // \Redis object whose first connect never succeeded — and such a handle
            // never re-handshakes, so every later command on it throws. SharedState
            // prefers the global, so the WebServer (which serves
            // Web/trigger_payment.php) sat in fail-safe until an operator restarted
            // it. The facade's SHARED_HANDLE_GRACE_PROBES now routes around a dead
            // global after ~2 windows, but leaving it null skips that degraded
            // period entirely and lets the lazy connect work immediately.
            $redis = null;
        }
    }
    $memcache = new \Memcached();
    $memcache->addServer('localhost', 11211);
    $db_config = include '/home/my/include/config/config.db.php';
    global $useMysqlRouter;
    if ($useMysqlRouter === true) {
        $mysql_db = new \Workerman\MySQL\Connection($db_config['db_host'], $db_config['db_port'], $db_config['db_user'], $db_config['db_pass'], $db_config['db_name'], 'utf8mb4');
    } else {
        $mysql_db = new \Workerman\MySQL\Connection(isset($db_config['db_hosts']) ? $db_config['db_hosts'][count($db_config['db_hosts']) - 1] : $db_config['db_host'], $db_config['db_port'], $db_config['db_user'], $db_config['db_pass'], $db_config['db_name'], 'utf8mb4');
    }
    // Lazy: the ZoneMTA DB is only needed by Web/logger.php. Connecting here
    // made an unreachable ZoneMTA host throw out of onWorkerStart, so every
    // WebServer worker (which also serves queue.php / trigger_payment.php)
    // crash-looped for the whole outage. See LazyMysqlConnection.
    require_once __DIR__.'/LazyMysqlConnection.php';
    $zone_db = new \LazyMysqlConnection(ZONEMTA_MYSQL_HOST, ZONEMTA_MYSQL_PORT, ZONEMTA_MYSQL_USERNAME, ZONEMTA_MYSQL_PASSWORD, ZONEMTA_MYSQL_DB, 'utf8mb4', 'zone_db');
    $GLOBALS['log_queries'] = false;
    $GLOBALS['disable_db_queries'] = true;
    require_once '/home/my/include/functions.inc.php';
    ini_set('error_reporting', E_ALL & ~E_NOTICE);
    \MyAdmin\App::session()->sessionid = 'WorkerManWeb';
    \MyAdmin\App::session()->account_id = 160308;
    \MyAdmin\App::session()->appnocache('ima', 'services');
    // MyAdmin SecretBox per-worker version probe (plan_2way §5.0.5): which /home/my HEAD and flags this process holds
    require_once __DIR__.'/SecretBoxProbe.php';
    \SecretBoxProbe::register($worker);
};

$web->onWorkerStop = function ($worker) {
};

$web->onConnect = function ($connection) {
    $connection->maxSendBufferSize = 50663296;
};
