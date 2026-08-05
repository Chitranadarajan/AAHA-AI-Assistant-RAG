<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/http.php';
require_once __DIR__ . '/../includes/db.php';

send_api_headers();
handle_options_request();
require_runtime_configuration();
enforce_same_origin();
require_method(['GET', 'DELETE']);

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'GET') {
    $sessionId = trim((string) ($_GET['session_id'] ?? ''));
} else {
    $input = read_json_body(4096);
    $sessionId = isset($input['session_id']) && is_string($input['session_id'])
        ? trim($input['session_id'])
        : '';
}

if (!valid_session_id($sessionId)) {
    json_response([
        'status' => 'error',
        'message' => 'A valid session ID is required.',
    ], 422);
}

try {
    $pdo = get_db_connection();
    if (!allow_request($pdo, client_rate_key('history'))) {
        header('Retry-After: 60');
        json_response([
            'status' => 'error',
            'message' => 'Too many requests. Please wait a minute and try again.',
        ], 429);
    }

    if ($method === 'GET') {
        $statement = $pdo->prepare(
            'SELECT sender, message, created_at
             FROM chat_messages
             WHERE session_id = ?
             ORDER BY id ASC
             LIMIT 100'
        );
        $statement->execute([$sessionId]);

        json_response([
            'status' => 'success',
            'messages' => $statement->fetchAll(),
        ]);
    }

    $statement = $pdo->prepare('DELETE FROM chat_sessions WHERE id = ?');
    $statement->execute([$sessionId]);
    json_response([
        'status' => 'success',
        'message' => 'Chat history deleted.',
    ]);
} catch (Throwable $exception) {
    app_log('error', 'history_api_failed', [
        'exception' => get_class($exception),
        'code' => (string) $exception->getCode(),
    ]);
    json_response([
        'status' => 'error',
        'message' => 'Chat history is temporarily unavailable.',
        'request_id' => request_id(),
    ], 500);
}
