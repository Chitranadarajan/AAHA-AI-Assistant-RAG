<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';

$issues = configuration_issues();
if ($issues !== []) {
    fwrite(STDERR, 'Cleanup stopped: invalid configuration (' .
        implode(', ', array_keys($issues)) . ").\n");
    exit(1);
}

try {
    $counts = cleanup_expired_data(get_db_connection());
    echo json_encode([
        'status' => 'success',
        'retention_days' => CHAT_RETENTION_DAYS,
        'deleted' => $counts,
        'completed_at' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $exception) {
    app_log('error', 'cleanup_failed', [
        'exception' => get_class($exception),
    ]);
    fwrite(STDERR, "Cleanup failed. Check the application log and database connection.\n");
    exit(1);
}
