<?php
// =====================================================
// api/v1/notifications/stream.php — SSE Real-time
// GET /api/v1/notifications/stream
// Client: new EventSource('/api/v1/notifications/stream')
// =====================================================
require_once __DIR__ . '/../../../bootstrap.php';

Middleware::requireAuth();

// SSE headers
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache, no-store');
header('X-Accel-Buffering: no');  // Nginx: disable buffering
header('Connection: keep-alive');

$uid     = (int)$_SESSION['user_id'];
$lastId  = (int)($_GET['lastEventId'] ?? 0);

// Limit: 1 connection per user (tracked in Redis)
if (class_exists('Ruya\\Cache\\CacheManager')) {
    $cache = \Ruya\Cache\CacheManager::getInstance();
    $connections = (int)$cache->get("sse_conn:{$uid}", 0);
    if ($connections > 2) {
        http_response_code(429);
        sse_event('error', ['message' => 'Too many connections']);
        exit;
    }
    $cache->increment("sse_conn:{$uid}", 1, 120);
}

// Max run time: 90 seconds (Nginx timeout friendly)
$maxTime = 90;
$start   = time();
$db      = Database::getInstance();

// Send initial ping
sse_event('connected', ['uid' => $uid, 'ts' => time()]);
flush();

while ((time() - $start) < $maxTime) {
    // Check for new notifications since lastId
    $rows = $db->fetchAll(
        "SELECT notification_id, title, body, type, link, created_at
         FROM notifications
         WHERE user_id=? AND notification_id > ? AND is_read=FALSE
         ORDER BY notification_id ASC LIMIT 10",
        'ii', $uid, $lastId
    );

    foreach ($rows as $row) {
        $lastId = max($lastId, (int)$row['notification_id']);
        sse_event('notification', [
            'id'      => $row['notification_id'],
            'title'   => $row['title'],
            'body'    => $row['body'],
            'type'    => $row['type'],
            'link'    => $row['link'],
            'time'    => $row['created_at'],
        ], (string)$lastId);
        flush();
    }

    // Heartbeat every 15s to keep connection alive
    if ((time() - $start) % 15 === 0) {
        sse_comment('heartbeat ' . time());
        flush();
    }

    if (connection_aborted()) break;
    sleep(3); // Poll interval
}

// Decrement connection counter
if (isset($cache)) $cache->increment("sse_conn:{$uid}", -1, 120);

sse_event('close', ['reason' => 'timeout']);

// ---- Helpers ----

function sse_event(string $event, array $data, string $id = ''): void {
    if ($id) echo "id: {$id}\n";
    echo "event: {$event}\n";
    echo "data: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
}

function sse_comment(string $msg): void {
    echo ": {$msg}\n\n";
}
