<?php

/** Stand-ins for the MyAdmin functions Web/queue.php calls. Only for tests run in their own process. */
function function_requirements($function)
{
}

function vps_queue_handler($master, $action, $row)
{
    return "vps:{$master['vps_id']}:{$action}:{$row['history_id']}:{$row['history_new_value']}\n";
}

function qs_queue_handler($master, $action, $row)
{
    return "qs:{$master['qs_id']}:{$action}:{$row['history_id']}:{$row['history_new_value']}\n";
}
