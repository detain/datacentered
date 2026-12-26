<?php

/**
 * \Workerman\MySQL\Connection without a server: the real query builder runs, the
 * finished SQL and its bound values are recorded, and answer() supplies the result.
 */
abstract class RecordingMysqlConnection extends \Workerman\MySQL\Connection
{
    /** @var array<int,array{sql:string,binds:array}> */
    public $calls = [];

    public function __construct()
    {
    }

    /**
     * @param string $sql   whitespace collapsed
     * @param array  $binds
     * @return mixed rows for a select, affected rows for an update
     */
    abstract protected function answer(string $sql, array $binds);

    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        if (trim($query) === '') {
            $query = $this->build();
            $params = $params ?: $this->getBindValues();
        }
        $this->resetAll();
        $sql = trim(preg_replace('/\s+/', ' ', $query));
        $this->calls[] = ['sql' => $sql, 'binds' => $params ?? []];

        return $this->answer($sql, $params ?? []);
    }

    public function row($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $rows = $this->query($query, $params);

        return $rows[0] ?? false;
    }

    public function column($query = '', $params = null)
    {
        $column = null;
        foreach ($this->query($query, $params) as $row) {
            $column[] = reset($row);
        }

        return $column;
    }

    /** @return array<int,array{sql:string,binds:array}> */
    public function callsLike(string $needle): array
    {
        return array_values(array_filter($this->calls, static function (array $call) use ($needle) {
            return stripos($call['sql'], $needle) !== false;
        }));
    }
}
