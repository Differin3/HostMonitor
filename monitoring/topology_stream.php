<?php
declare(strict_types=1);

/**
 * SSE-сигнал для карты сети: панель получает событие «topology» и сама
 * подтягивает свежий /api/topology.php. Так карта обновляется почти сразу
 * и не держит лишних запросов, если вкладка скрыта.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unauthorized';
    exit;
}
// SSE держит соединение минутами — session lock не оставляем.
session_write_close();

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
@ini_set('implicit_flush', '1');
while (ob_get_level() > 0) {
    ob_end_flush();
}

set_time_limit(0);
ignore_user_abort(true);

$interval = 6;

function topology_stream_emit(string $event, array $payload): void
{
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
}

topology_stream_emit('ready', ['interval' => $interval]);

while (!connection_aborted()) {
    topology_stream_emit('topology', ['ts' => time(), 'interval' => $interval]);
    echo ': ping ' . time() . "\n\n";
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
    if (connection_aborted()) {
        break;
    }
    sleep($interval);
}
