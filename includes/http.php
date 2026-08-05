<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/logger.php';

function request_id(): string
{
    static $id = null;
    if ($id === null) {
        $id = bin2hex(random_bytes(8));
    }
    return $id;
}

function request_is_https(): bool
{
    if (strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on') {
        return true;
    }

    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (in_array($remote, TRUSTED_PROXY_IPS, true)) {
        $forwarded = explode(',', strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        return trim($forwarded[0] ?? '') === 'https';
    }
    return false;
}

function send_api_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Request-ID: ' . request_id());

    if (APP_ENV === 'production' && request_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/**
 * @param array<string, mixed> $payload
 */
function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function require_runtime_configuration(): void
{
    $issues = configuration_issues();
    if ($issues === []) {
        return;
    }

    app_log('critical', 'runtime_configuration_invalid', [
        'issue_fields' => implode(',', array_keys($issues)),
    ]);
    json_response([
        'status' => 'error',
        'message' => 'The assistant is not configured for this environment.',
        'request_id' => request_id(),
    ], 503);
}

function handle_options_request(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/**
 * @param list<string> $allowed
 */
function require_method(array $allowed): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        json_response([
            'status' => 'error',
            'message' => 'Method not allowed.',
        ], 405);
    }
}

function expected_origin(): string
{
    $parts = parse_url(APP_URL);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return '';
    }
    $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
    $scheme = strtolower((string) $parts['scheme']);
    $port = isset($parts['port']) ? (int) $parts['port'] : null;
    if ($port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
        $origin .= ':' . (int) $parts['port'];
    }
    return $origin;
}

function enforce_same_origin(): void
{
    if (defined('APP_ENV') && APP_ENV === 'development') {
        return;
    }

    $fetchSite = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($fetchSite === 'cross-site') {
        json_response([
            'status' => 'error',
            'message' => 'Cross-site requests are not allowed.',
        ], 403);
    }

    $origin = rtrim(strtolower((string) ($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
    $expected = expected_origin();
    if ($origin !== '' && ($expected === '' || !hash_equals($expected, $origin))) {
        json_response([
            'status' => 'error',
            'message' => 'Request origin is not allowed.',
        ], 403);
    }
}

/**
 * @return array<string, mixed>
 */
function read_json_body(int $maxBytes = 16384): array
{
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        json_response([
            'status' => 'error',
            'message' => 'Content-Type must be application/json.',
        ], 415);
    }

    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > $maxBytes) {
        json_response([
            'status' => 'error',
            'message' => 'Request body is too large.',
        ], 413);
    }

    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || strlen($raw) > $maxBytes) {
        json_response([
            'status' => 'error',
            'message' => 'Request body is too large.',
        ], 413);
    }

    try {
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        json_response([
            'status' => 'error',
            'message' => 'Request body must be valid JSON.',
        ], 400);
    }

    if (!is_array($decoded)) {
        json_response([
            'status' => 'error',
            'message' => 'Request body must be a JSON object.',
        ], 400);
    }
    return $decoded;
}

function base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function new_session_id(): string
{
    $token = base64url_encode(random_bytes(24));
    $signature = base64url_encode(hash_hmac('sha256', $token, APP_KEY, true));
    return 'sess_' . $token . '.' . $signature;
}

function valid_session_id(string $sessionId): bool
{
    if (preg_match('/^sess_([A-Za-z0-9_-]{32})\.([A-Za-z0-9_-]{43})$/', $sessionId, $matches) !== 1) {
        return false;
    }
    $expected = base64url_encode(hash_hmac('sha256', $matches[1], APP_KEY, true));
    return hash_equals($expected, $matches[2]);
}

function client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
    if (!in_array($remote, TRUSTED_PROXY_IPS, true)) {
        return $remote;
    }

    $forwarded = explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    $candidate = trim($forwarded[0] ?? '');
    return filter_var($candidate, FILTER_VALIDATE_IP) !== false ? $candidate : $remote;
}

function client_rate_key(string $scope = 'chat'): string
{
    return hash_hmac('sha256', client_ip() . '|' . $scope, APP_KEY);
}

function normalize_user_message(string $message): string
{
    $message = str_replace(["\r\n", "\r"], "\n", $message);
    $message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? $message;
    return trim($message);
}

function health_details_authorized(): bool
{
    if (APP_ENV !== 'production') {
        return true;
    }
    $provided = (string) ($_SERVER['HTTP_X_HEALTH_TOKEN'] ?? '');
    return HEALTH_TOKEN !== '' && $provided !== '' && hash_equals(HEALTH_TOKEN, $provided);
}

function is_exact_greeting(string $message): bool
{
    $clean = mb_strtolower(trim(preg_replace('/[^\p{L}\p{N}\s]/u', '', $message) ?? $message));
    return preg_match('/^(hi+|hello+|hey+|hie+|hiya+|hlo+|hllo+|good\s*morning|good\s*afternoon|good\s*evening|vanakkam|namaste|greetings|heyya|sup)$/u', $clean) === 1;
}

function is_exact_farewell(string $message): bool
{
    $clean = mb_strtolower(trim(preg_replace('/[^\p{L}\p{N}\s]/u', '', $message) ?? $message));
    return preg_match('/^(bye+|goodbye+|thanks+|thank\s*you|thankyou|see\s*you|cya|take\s*care)$/u', $clean) === 1;
}
