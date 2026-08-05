<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/ollama.php';

/** @var array<string, array{ok: bool, detail: string}> $checks */
$checks = [];
$checks['php_version'] = [
    'ok' => version_compare(PHP_VERSION, '8.0.0', '>='),
    'detail' => PHP_VERSION,
];

foreach (['curl', 'json', 'openssl', 'PDO', 'pdo_mysql'] as $extension) {
    $checks['extension_' . strtolower($extension)] = [
        'ok' => extension_loaded($extension),
        'detail' => extension_loaded($extension) ? 'loaded' : 'missing',
    ];
}
$checks['utf8_runtime'] = [
    'ok' => function_exists('mb_strlen') && function_exists('mb_substr'),
    'detail' => function_exists('mb_strlen') && function_exists('mb_substr')
        ? 'mbstring or Composer polyfill'
        : 'missing',
];

$issues = configuration_issues();
$checks['configuration'] = [
    'ok' => $issues === [],
    'detail' => $issues === [] ? 'valid' : 'invalid fields: ' . implode(', ', array_keys($issues)),
];

$databaseReady = false;
if ($issues === []) {
    try {
        $pdo = get_db_connection();
        $databaseReady = true;
        $checks['database'] = ['ok' => true, 'detail' => 'schema ' . SCHEMA_VERSION];
        $checks['knowledge_index'] = [
            'ok' => knowledge_index_ready($pdo),
            'detail' => knowledge_index_ready($pdo) ? 'ready' : 'missing or incomplete',
        ];
    } catch (Throwable $exception) {
        $checks['database'] = ['ok' => false, 'detail' => 'unavailable'];
        $checks['knowledge_index'] = ['ok' => false, 'detail' => 'not checked'];
    }
} else {
    $checks['database'] = ['ok' => false, 'detail' => 'not checked'];
    $checks['knowledge_index'] = ['ok' => false, 'detail' => 'not checked'];
}

$ollama = extension_loaded('curl') && $issues === []
    ? OllamaClient::status()
    : ['reachable' => false, 'chat_model' => false, 'embed_model' => false];
$checks['ollama'] = [
    'ok' => (bool) $ollama['reachable'],
    'detail' => $ollama['reachable'] ? 'reachable' : 'unavailable',
];
$checks['chat_model'] = [
    'ok' => (bool) $ollama['chat_model'],
    'detail' => $ollama['chat_model'] ? CHAT_MODEL : 'missing',
];
$checks['embedding_model'] = [
    'ok' => (bool) $ollama['embed_model'],
    'detail' => $ollama['embed_model'] ? EMBED_MODEL : 'missing',
];

$ready = !in_array(false, array_column($checks, 'ok'), true);
echo 'AAHA AI Assistant ' . APP_VERSION . " production self-check\n";
foreach ($checks as $name => $check) {
    echo sprintf(
        "[%s] %-22s %s\n",
        $check['ok'] ? 'OK' : 'FAIL',
        $name,
        $check['detail']
    );
}
echo $ready ? "READY\n" : "NOT READY\n";
exit($ready ? 0 : 1);
