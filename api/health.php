<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/http.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/ollama.php';

send_api_headers();
handle_options_request();
require_method(['GET']);

$configurationIssues = configuration_issues();
$configurationReady = $configurationIssues === [];
$databaseReady = false;
$documentCount = 0;
$chunkCount = 0;
$embeddingCount = 0;
$healthRateAllowed = true;

if ($configurationReady) {
    try {
        $pdo = get_db_connection();
        $databaseReady = true;
        $healthRateAllowed = allow_request($pdo, client_rate_key('health'));
        if ($healthRateAllowed) {
            $documentCount = (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn();
            $chunkCount = (int) $pdo->query('SELECT COUNT(*) FROM document_chunks')->fetchColumn();
            $embeddingStatement = $pdo->prepare(
                'SELECT COUNT(*) FROM embeddings WHERE model = ?'
            );
            $embeddingStatement->execute([EMBED_MODEL]);
            $embeddingCount = (int) $embeddingStatement->fetchColumn();
        }
    } catch (Throwable $exception) {
        app_log('warning', 'health_database_check_failed', [
            'exception' => get_class($exception),
            'code' => (string) $exception->getCode(),
        ]);
    }
}

$ollama = $configurationReady && $databaseReady && $healthRateAllowed
    ? OllamaClient::status()
    : [
        'reachable' => false,
        'chat_model' => false,
        'embed_model' => false,
        'models' => [],
    ];

$knowledgeReady = $chunkCount > 0 && $embeddingCount === $chunkCount;
$ready = $configurationReady
    && $healthRateAllowed
    && $databaseReady
    && $ollama['reachable']
    && $ollama['chat_model']
    && $ollama['embed_model']
    && $knowledgeReady;

if (!$healthRateAllowed) {
    $detailMessage = 'Too many health requests. Wait one minute.';
} elseif (!$configurationReady) {
    $detailMessage = 'Complete the required application configuration.';
} elseif (!$databaseReady) {
    $detailMessage = 'Start MySQL and check the database settings and schema.';
} elseif (!$ollama['reachable']) {
    $detailMessage = 'Start Ollama to enable local AI responses.';
} elseif (!$ollama['chat_model']) {
    $detailMessage = 'Install the configured chat model: ollama pull ' . CHAT_MODEL;
} elseif (!$ollama['embed_model']) {
    $detailMessage = 'Install the embedding model: ollama pull ' . EMBED_MODEL;
} elseif ($chunkCount === 0) {
    $detailMessage = 'Index the AAHA knowledge base to finish setup.';
} elseif ($embeddingCount !== $chunkCount) {
    $detailMessage = 'Re-index the knowledge base to repair missing embeddings.';
} else {
    $detailMessage = 'Local AI and the AAHA knowledge base are ready.';
}

$payload = [
    'status' => $ready ? 'ready' : 'unavailable',
    'message' => $ready ? 'Service ready.' : 'Service unavailable.',
    'version' => APP_VERSION,
    'request_id' => request_id(),
];

if (!$healthRateAllowed) {
    header('Retry-After: 60');
}

if (health_details_authorized()) {
    $payload['message'] = $detailMessage;
    $payload['checks'] = [
        'configuration' => $configurationReady,
        'database' => $databaseReady,
        'ollama' => $ollama['reachable'],
        'chat_model' => $ollama['chat_model'],
        'embed_model' => $ollama['embed_model'],
        'knowledge_base' => $knowledgeReady,
    ];
    $payload['index'] = [
        'documents' => $documentCount,
        'chunks' => $chunkCount,
        'embeddings' => $embeddingCount,
    ];
    $payload['configuration'] = [
        'issue_fields' => array_keys($configurationIssues),
        'chat_model' => CHAT_MODEL,
        'embed_model' => EMBED_MODEL,
    ];
}

json_response($payload, $ready ? 200 : ($healthRateAllowed ? 503 : 429));
