<?php

/**
 * Web/queue.php get_queue / get_qs_queue: which rows a host is sent, and in what order.
 */

namespace {
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunInSeparateProcess;
    use PHPUnit\Framework\TestCase;

    require_once __DIR__.'/TestBootstrap.php';
    require_once __DIR__.'/RecordingMysqlConnection.php';

    final class GetQueueFakeDb extends RecordingMysqlConnection
    {
        /** @var array */
        public $queued = [];

        protected function answer(string $sql, array $binds)
        {
            if (stripos($sql, 'queue_log') !== false) {
                return $this->queued;
            }

            return [['vps_id' => 42, 'qs_id' => 42]];
        }
    }

    class QueueEndpointGetQueueTest extends TestCase
    {
        public static function actions(): array
        {
            return [
                'vps' => ['get_queue', 'vps', 'vps', 'vpsqueue'],
                'quickservers' => ['get_qs_queue', 'quickservers', 'qs', 'quickserversqueue'],
            ];
        }

        #[DataProvider('actions')]
        #[RunInSeparateProcess]
        #[PreserveGlobalState(false)]
        public function testSendsTheHostsQueuedRowsInOrder(string $action, string $table, string $prefix, string $section): void
        {
            require_once __DIR__.'/fixtures/queue_handler_stubs.php';
            $db = new GetQueueFakeDb();
            $db->queued = [
                ['history_id' => 9, 'history_type' => '100', 'history_new_value' => 'stop'],
                ['history_id' => 3, 'history_type' => '99', 'history_new_value' => 'start'],
            ];
            $GLOBALS['mysql_db'] = $db;
            $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
            $_GET = [];
            $_POST = ['action' => $action];

            ob_start();
            include __DIR__.'/../Web/queue.php';
            $output = ob_get_clean();

            $this->assertSame("{$prefix}:42:get_queue:9:stop\n{$prefix}:42:get_queue:3:start\n", $output);
            $queries = $db->callsLike('queue_log');
            $this->assertCount(1, $queries);
            $this->assertSame(['id' => 42], $queries[0]['binds']);
            $sql = $queries[0]['sql'];
            $this->assertStringStartsWith("select queue_log.*, {$table}.* from (select distinct history_type from queue_log where history_section='{$section}') queued", $sql);
            $this->assertStringContainsString("where {$prefix}_server=:id", $sql);
            // the order the old query read them in: the history_both index
            $this->assertStringEndsWith('order by queue_log.history_type, queue_log.history_id', $sql);
        }
    }
}
