<?php

use Workerman\Worker;

/**
 * A \Workerman\MySQL\Connection that never blocks worker startup and fails
 * fast while its server is unreachable.
 *
 * The stock Connection opens PDO inside its constructor, with no connect
 * timeout. start_task.php raises default_socket_timeout to 1200 in the master
 * (at include time), so every worker inherits it, and an unreachable host
 * stalls the constructor until TCP gives up. When that constructor lives in
 * onWorkerStart, the PDOException escapes it and the worker exits, the master
 * forks a new one, and the WebServer crash-loops for as long as the database
 * is down. The WebServer also serves Web/queue.php and
 * Web/trigger_payment.php, so a ZoneMTA outage took both of those down with it.
 *
 * This subclass:
 *  - does NOT connect in the constructor. The parent's execute()/beginTrans()
 *    already call connect() when $pdo is null, so the first query connects.
 *  - bounds each connect attempt with PDO::ATTR_TIMEOUT (default 5s).
 *  - after a failed attempt, throws immediately (no network I/O) for
 *    $retryInterval seconds, so a down server costs one bounded wait per
 *    window instead of one per request on a single-threaded event loop.
 *  - logs once when an outage starts and once when it recovers.
 *  - keeps rollBackTrans() safe with no handle: the parent's execute() calls it
 *    from its catch block, and on a null $pdo that turned the real "cannot
 *    connect" PDOException into "Call to a member function inTransaction() on
 *    null".
 *
 * Every failure surfaces as a \PDOException with errorInfo[1] set, so callers
 * need a single catch.
 */
class LazyMysqlConnection extends \Workerman\MySQL\Connection
{
    public const DEFAULT_CONNECT_TIMEOUT = 5;
    public const DEFAULT_RETRY_INTERVAL = 30;
    /** MySQL client error "Can't connect to MySQL server", reused for the fast-fail. */
    public const ERROR_CANNOT_CONNECT = 2002;

    /** @var string name used in log lines */
    private $label;
    /** @var int */
    private $connectTimeout;
    /** @var int */
    private $retryInterval;
    /** @var int|null unix time of the last failed connect, null while healthy */
    private $lastFailureAt = null;
    /** @var bool whether the current outage has been logged */
    private $outageLogged = false;

    public function __construct($host, $port, $user, $password, $db_name, $charset = 'utf8mb4', string $label = 'mysql', int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT, int $retryInterval = self::DEFAULT_RETRY_INTERVAL)
    {
        // Same settings shape the parent's connect() reads; deliberately no
        // parent::__construct(), which would connect right here.
        $this->settings = [
            'host' => $host,
            'port' => $port,
            'user' => $user,
            'password' => $password,
            'dbname' => $db_name,
            'charset' => $charset,
        ];
        $this->label = $label;
        $this->connectTimeout = max(1, $connectTimeout);
        $this->retryInterval = max(0, $retryInterval);
    }

    /**
     * Whether $e means "the server could not be reached", as opposed to an SQL
     * error. The parent's execute() re-wraps most PDOExceptions into a fresh
     * one that keeps only getCode() (errorInfo is dropped), so fall back to
     * that code.
     */
    public static function isConnectionError(\Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        $code = (int) ($e->errorInfo[1] ?? $e->getCode());
        // 2002/2003 cannot connect, 2005 unknown host, 2006 gone away, 2013 lost during query
        return in_array($code, [2002, 2003, 2005, 2006, 2013], true);
    }

    /**
     * Whether a PDO handle is currently open (no I/O).
     */
    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    protected function connect()
    {
        if ($this->lastFailureAt !== null && ($this->now() - $this->lastFailureAt) < $this->retryInterval) {
            throw $this->fastFail();
        }
        $dsn = 'mysql:dbname='.$this->settings['dbname'].';host='.$this->settings['host'].';port='.$this->settings['port'];
        $charset = !empty($this->settings['charset']) ? $this->settings['charset'] : 'utf8';
        try {
            $pdo = $this->createPdo($dsn, (string) $this->settings['user'], (string) $this->settings['password'], [
                \PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES '.$charset,
                \PDO::ATTR_TIMEOUT => $this->connectTimeout,
            ]);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, false);
            $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        } catch (\PDOException $e) {
            $this->pdo = null;
            $this->lastFailureAt = $this->now();
            if (!$this->outageLogged) {
                $this->outageLogged = true;
                $this->log("{$this->label}: cannot connect to {$this->settings['host']}:{$this->settings['port']} ({$e->getMessage()}); queries fail fast, retrying every {$this->retryInterval}s");
            }
            throw $e;
        }
        $this->pdo = $pdo;
        $this->lastFailureAt = null;
        if ($this->outageLogged) {
            $this->outageLogged = false;
            $this->log("{$this->label}: reconnected to {$this->settings['host']}:{$this->settings['port']}");
        }
    }

    public function rollBackTrans()
    {
        if ($this->pdo === null) {
            return true;
        }
        return parent::rollBackTrans();
    }

    /**
     * Opens the PDO handle. Seam for tests.
     *
     * @param array<int, mixed> $options
     */
    protected function createPdo(string $dsn, string $user, string $password, array $options): \PDO
    {
        return new \PDO($dsn, $user, $password, $options);
    }

    /**
     * Seam for tests.
     */
    protected function now(): int
    {
        return time();
    }

    /**
     * Seam for tests.
     */
    protected function log(string $message): void
    {
        Worker::safeEcho($message."\n");
    }

    private function fastFail(): \PDOException
    {
        $wait = $this->retryInterval - ($this->now() - $this->lastFailureAt);
        $message = "{$this->label}: {$this->settings['host']}:{$this->settings['port']} unreachable, next connect attempt in {$wait}s";
        $e = new \PDOException($message, self::ERROR_CANNOT_CONNECT);
        // The parent's execute() reads errorInfo[1] to decide whether to retry.
        $e->errorInfo = ['HY000', self::ERROR_CANNOT_CONNECT, $message];
        return $e;
    }
}
