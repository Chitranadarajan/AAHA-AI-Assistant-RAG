<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/http.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/rag.php';

send_api_headers();
handle_options_request();
require_runtime_configuration();
enforce_same_origin();
require_method(['POST']);

$startedAt = microtime(true);
$input = read_json_body(min(65536, (MAX_MESSAGE_CHARS * 4) + 4096));
$message = isset($input['message']) && is_string($input['message'])
    ? normalize_user_message($input['message'])
    : '';
$sessionId = isset($input['session_id']) && is_string($input['session_id'])
    ? trim($input['session_id'])
    : '';
$userName = isset($input['user_name']) && is_string($input['user_name'])
    ? trim(preg_replace('/[^\p{L}\s]/u', '', $input['user_name']) ?? $input['user_name'])
    : '';

if ($message === '') {
    json_response([
        'status' => 'error',
        'message' => 'Please enter a question.',
    ], 422);
}

if (mb_strlen($message) > MAX_MESSAGE_CHARS) {
    json_response([
        'status' => 'error',
        'message' => 'Please keep the question under ' . MAX_MESSAGE_CHARS . ' characters.',
    ], 422);
}

if ($sessionId === '') {
    $sessionId = new_session_id();
} elseif (!valid_session_id($sessionId)) {
    json_response([
        'status' => 'error',
        'message' => 'The chat session ID is invalid. Start a new chat and try again.',
    ], 422);
}

try {
    $pdo = get_db_connection();
    if (!allow_request($pdo, client_rate_key())) {
        header('Retry-After: 60');
        json_response([
            'status' => 'error',
            'message' => 'Too many requests. Please wait a minute and try again.',
        ], 429);
    }

    if (!knowledge_index_ready($pdo)) {
        json_response([
            'status' => 'error',
            'message' => 'The assistant knowledge index is unavailable.',
            'request_id' => request_id(),
        ], 503);
    }

    create_or_touch_session($pdo, $sessionId);

    $historyStatement = $pdo->prepare(
        'SELECT sender, message
         FROM chat_messages
         WHERE session_id = ?
         ORDER BY id DESC
         LIMIT ' . HISTORY_LIMIT
    );
    $historyStatement->execute([$sessionId]);
    $history = array_reverse($historyStatement->fetchAll());

    $userStatement = $pdo->prepare(
        "INSERT INTO chat_messages (session_id, sender, message)
         VALUES (?, 'user', ?)"
    );
    $userStatement->execute([$sessionId, $message]);

    $chunks = [];
    $retrievalMethod = 'conversation';
    $embeddingAvailable = true;

    if (is_exact_greeting($message)) {
        $answer = $userName !== ''
            ? "Hi " . $userName . ", how can I help you today?"
            : "How can I help you today?";
    } elseif (is_exact_farewell($message)) {
        $answer = "Thank you for contacting AAHA Solutions. Have a great day!";
    } else {
        try {
            $queryEmbedding = EmbeddingGenerator::generate($message);
        } catch (OllamaException $exception) {
            $queryEmbedding = null;
            $embeddingAvailable = false;
            app_log('warning', 'query_embedding_unavailable', [
                'exception' => get_class($exception),
            ]);
        }

        $chunks = RAGPipeline::retrieve($pdo, $message, $queryEmbedding, TOP_K);
        if ($chunks === []) {
            $answer = RAGPipeline::FALLBACK_ANSWER;
            $retrievalMethod = $embeddingAvailable ? 'hybrid' : 'lexical';
        } else {
            $retrievalMethod = $chunks[0]['retrieval'];
            $answer = RAGPipeline::generateAnswer($message, $chunks, $history);
        }
    }

    $normalizedAnswer = mb_strtolower($answer);
    $isRefusal = str_contains($normalizedAnswer, "couldn't find verified information about your request")
        || str_contains($normalizedAnswer, "i'm sorry, but i couldn't find")
        || str_contains($normalizedAnswer, "couldn't find that information")
        || str_contains($normalizedAnswer, 'could not find that information')
        || str_contains($normalizedAnswer, "can only assist with questions related to this application");
    $grounded = $chunks !== [] && !$isRefusal;
    $sources = $grounded ? RAGPipeline::publicSources($chunks) : [];

    $aiStatement = $pdo->prepare(
        "INSERT INTO chat_messages (session_id, sender, message)
         VALUES (?, 'ai', ?)"
    );
    $aiStatement->execute([$sessionId, $answer]);

    json_response([
        'status' => 'success',
        'session_id' => $sessionId,
        'message' => $answer,
        'sources' => $sources,
        'meta' => [
            'grounded' => $grounded,
            'retrieval' => $retrievalMethod,
            'version' => APP_VERSION,
            'processing_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ],
    ]);
} catch (OllamaException $exception) {
    app_log('error', 'ollama_chat_failed', [
        'exception' => get_class($exception),
    ]);
    json_response([
        'status' => 'error',
        'message' =>
            'The local AI model is unavailable. Check that Ollama is running and the configured models are installed.',
        'request_id' => request_id(),
    ], 503);
} catch (Throwable $exception) {
    app_log('error', 'chat_api_failed', [
        'exception' => get_class($exception),
        'code' => (string) $exception->getCode(),
    ]);
    json_response([
        'status' => 'error',
        'message' => 'The assistant could not process that request. Please try again.',
        'request_id' => request_id(),
    ], 500);
}
