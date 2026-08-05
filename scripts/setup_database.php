<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';

$issues = configuration_issues();
if ($issues !== []) {
    fwrite(STDERR, "Configuration is invalid:\n");
    foreach ($issues as $field => $message) {
        fwrite(STDERR, "- {$field}: {$message}\n");
    }
    exit(1);
}

try {
    $pdo = setup_database();
    assert_schema_ready($pdo);
    echo 'Database and schema version ' . SCHEMA_VERSION . " are ready.\n";
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        "Database setup failed. Use an account with CREATE privileges or import setup.sql as an administrator.\n"
    );
    exit(1);
}
