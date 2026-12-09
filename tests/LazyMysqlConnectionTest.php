<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TestBootstrap.php';
require_once __DIR__.'/../Applications/Chat/LazyMysqlConnection.php';

/**
 * Test double: scripted PDO factory, controllable clock, captured log.
 */
final class ScriptedLazyMysqlConnection extends LazyMysqlConnection
{
    /** @var int */
    public $clock = 1000;
    /** @var list<array{dsn:string, options:array<int,mixed>}> */
    public $attempts = [];
    /** @var list<string> */
    public $logs = [];
    /** @var bool */
    public $reachable = false;

    protected function createPdo(string $dsn, string $user, string $password, array $options): \PDO
    {
        $this->attempts[] = ['dsn' => $dsn, 'options' => $options];
        if (!$this->reachable) {
            $e = new \PDOException('SQLSTATE[HY000] [2002] Connection timed out', 2002);
            $e->errorInfo = ['HY000', 2002, 'Connection timed out'];
            throw $e;
        }
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE mail_logentry (id INTEGER PRIMARY KEY, action TEXT)');
        return $pdo;
    }

    protected function now(): int
    {
        return $this->clock;
    }

    protected function log(string $message): void
    {
        $this->logs[] = $message;
    }
}

/**
 * Web/logger.php's ZoneMTA connection (Applications/Chat/LazyMysqlConnection.php):
 * an unreachable ZoneMTA DB must not crash WebServer startup, block every
 * request, or hide the real error behind a null-handle Error.
 */
final class LazyMysqlConnectionTest extends TestCase
{
    private function conn(int $retry = 30): ScriptedLazyMysqlConnection
    {
        return new ScriptedLazyMysqlConnection('zonemta.invalid', 3306, 'u', 'p', 'zonemta', 'utf8mb4', 'zone_db', 5, $retry);
    }

    public function testConstructorDoesNotConnect(): void
    {
        $db = $this->conn();
        $this->assertSame([], $db->attempts);
        $this->assertFalse($db->isConnected());
    }

    public function testUnreachableServerThrowsPdoExceptionNotNullHandleError(): void
    {
        $db = $this->conn();
        try {
            $db->query('SELECT 1');
            $this->fail('expected PDOException');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('Connection timed out', $e->getMessage());
            $this->assertTrue(LazyMysqlConnection::isConnectionError($e));
        }
        $this->assertCount(1, $db->attempts);
        $this->assertFalse($db->isConnected());
    }

    public function testConnectAttemptUsesBoundedTimeoutAndCharset(): void
    {
        $db = $this->conn();
        try {
            $db->query('SELECT 1');
        } catch (\PDOException $e) {
        }
        $this->assertSame('mysql:dbname=zonemta;host=zonemta.invalid;port=3306', $db->attempts[0]['dsn']);
        $this->assertSame(5, $db->attempts[0]['options'][\PDO::ATTR_TIMEOUT]);
        $this->assertSame('SET NAMES utf8mb4', $db->attempts[0]['options'][\PDO::MYSQL_ATTR_INIT_COMMAND]);
    }

    public function testFailsFastWithoutNetworkInsideRetryWindowAndLogsOncePerOutage(): void
    {
        $db = $this->conn(30);
        for ($i = 0; $i < 5; $i++) {
            $db->clock += 5; // 5..25s after the first failure: still inside the window
            try {
                $db->query('SELECT 1');
                $this->fail('expected PDOException');
            } catch (\PDOException $e) {
                $this->assertTrue(LazyMysqlConnection::isConnectionError($e));
            }
        }
        $this->assertCount(1, $db->attempts, 'only the first query may touch the network');
        $this->assertCount(1, $db->logs);
        $this->assertStringContainsString('zone_db: cannot connect to zonemta.invalid:3306', $db->logs[0]);

        $db->clock += 10; // window elapsed: one new attempt, still down, no second log line
        try {
            $db->query('SELECT 1');
        } catch (\PDOException $e) {
        }
        $this->assertCount(2, $db->attempts);
        $this->assertCount(1, $db->logs);
    }

    public function testFastFailMessageSaysWhenTheNextAttemptIs(): void
    {
        $db = $this->conn(30);
        try {
            $db->query('SELECT 1');
        } catch (\PDOException $e) {
        }
        $db->clock += 12;
        try {
            $db->query('SELECT 1');
            $this->fail('expected PDOException');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('next connect attempt in 18s', $e->getMessage());
        }
    }

    public function testRecoversAfterRetryWindowAndLogsRecovery(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is needed for the stand-in server');
        }
        $db = $this->conn(30);
        try {
            $db->query('SELECT 1');
        } catch (\PDOException $e) {
        }
        $db->reachable = true;
        $db->clock += 31;
        $id = $db->insert('mail_logentry')->cols(['action' => 'queued'])->query();
        $this->assertSame(1, (int) $id);
        $this->assertTrue($db->isConnected());
        $this->assertCount(2, $db->logs);
        $this->assertStringContainsString('zone_db: reconnected', $db->logs[1]);
        // healthy again: a later failure starts a NEW outage and is logged again
        $db->closeConnection();
        $db->reachable = false;
        try {
            $db->query('SELECT 1');
        } catch (\PDOException $e) {
        }
        $this->assertCount(3, $db->logs);
    }

    public function testFirstQueryConnectsWhenReachable(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is needed for the stand-in server');
        }
        $db = $this->conn();
        $db->reachable = true;
        $this->assertSame([['x' => 1]], $db->query('SELECT 1 AS x'));
        $this->assertCount(1, $db->attempts);
        $this->assertSame([], $db->logs);
    }

    public function testRollBackWithoutHandleIsANoOp(): void
    {
        $this->assertTrue($this->conn()->rollBackTrans());
    }

    public function testSqlErrorsAreNotClassifiedAsConnectionErrors(): void
    {
        $this->assertFalse(LazyMysqlConnection::isConnectionError(new \PDOException("SQL:INSERT ... SQLSTATE[42S22]: Column not found", 42)));
        $this->assertFalse(LazyMysqlConnection::isConnectionError(new \PDOException('dup', 23000)));
        $this->assertFalse(LazyMysqlConnection::isConnectionError(new \RuntimeException('x', 2002)));
        // the parent's execute() re-wraps a failed connect keeping only the code
        $this->assertTrue(LazyMysqlConnection::isConnectionError(new \PDOException('SQL:SELECT 1 SQLSTATE[HY000] [2002] Connection refused', 2002)));
    }

    public function testRealPdoConnectFailureIsBoundedAndClassified(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql not loaded');
        }
        $db = new LazyMysqlConnection('127.0.0.1', 1, 'u', 'p', 'x', 'utf8mb4', 'probe', 2, 30);
        $start = microtime(true);
        try {
            $db->query('SELECT 1');
            $this->fail('expected PDOException');
        } catch (\PDOException $e) {
            $this->assertTrue(LazyMysqlConnection::isConnectionError($e), $e->getMessage());
        }
        $this->assertLessThan(5.0, microtime(true) - $start);
    }
}
