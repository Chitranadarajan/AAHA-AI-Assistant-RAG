<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Structured, privacy-conscious application logging. User questions, model
 * answers, credentials, tokens, and document contents must never be passed in
 * the context array.
 *
 * @param array<string, scalar|null> $context
 */
function app_log(string $level, string $event, array $context = []): void
{
    $priorities = [
        'debug' => 10,
        'info' => 20,
        'warning' => 30,
        'error' => 40,
        'critical' => 50,
    ];
    $configured = $priorities[LOG_LEVEL] ?? $priorities['warning'];
    $priority = $priorities[$level] ?? $priorities['warning'];
    if ($priority < $configured) {
        return;
    }

    $safe = [];
    foreach ($context as $key => $value) {
        if (preg_match('/pass|secret|token|key|message|question|content/i', $key) === 1) {
            continue;
        }
        if (is_string($value)) {
            $safe[$key] = mb_substr($value, 0, 300);
        } elseif (is_scalar($value) || $value === null) {
            $safe[$key] = $value;
        }
    }

    error_log((string) json_encode([
        'time' => gmdate('c'),
        'level' => $level,
        'event' => $event,
        'request_id' => function_exists('request_id') ? request_id() : null,
        'context' => $safe,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}
