<?php
declare(strict_types=1);

$autoloadPath = dirname(__DIR__) . '/vendor/autoload.php';
if (is_readable($autoloadPath)) {
    require_once $autoloadPath;
}

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

/**
 * Load a small dependency-free .env file without overriding environment
 * variables supplied by Apache, PHP-FPM, containers, or the operating system.
 */
function load_env_file(string $path): void
{
    if (!is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$name, $value] = array_map('trim', explode('=', $line, 2));
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $name) || getenv($name) !== false) {
            continue;
        }

        $length = strlen($value);
        if ($length >= 2) {
            $first = $value[0];
            $last = $value[$length - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }

        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }
}

function env_string(string $key, string $default): string
{
    $value = getenv($key);
    return $value === false ? $default : trim((string) $value);
}

function env_int(string $key, int $default, int $min, int $max): int
{
    $value = filter_var(getenv($key), FILTER_VALIDATE_INT);
    if ($value === false) {
        return $default;
    }
    return max($min, min($max, (int) $value));
}

function env_float(string $key, float $default, float $min, float $max): float
{
    $raw = getenv($key);
    if ($raw === false || !is_numeric($raw)) {
        return $default;
    }
    return max($min, min($max, (float) $raw));
}

function env_bool(string $key, bool $default): bool
{
    $raw = getenv($key);
    if ($raw === false) {
        return $default;
    }
    $value = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $value ?? $default;
}

/**
 * @return list<string>
 */
function env_csv(string $key): array
{
    $raw = env_string($key, '');
    if ($raw === '') {
        return [];
    }
    return array_values(array_filter(
        array_map('trim', explode(',', $raw)),
        static fn (string $value): bool => $value !== ''
    ));
}

load_env_file(dirname(__DIR__) . '/.env');

define('APP_VERSION', '1.1.0');
define('SCHEMA_VERSION', '2');
define('APP_ENV', strtolower(env_string('APP_ENV', 'production')));
define('APP_URL', rtrim(env_string('APP_URL', ''), '/'));
define('APP_KEY', env_string('APP_KEY', ''));
define('ALLOW_INSECURE_HTTP', env_bool('ALLOW_INSECURE_HTTP', false));
define('LOG_LEVEL', strtolower(env_string('LOG_LEVEL', 'warning')));

define('DB_HOST', env_string('DB_HOST', '127.0.0.1'));
define('DB_PORT', env_int('DB_PORT', 3306, 1, 65535));
define('DB_NAME', env_string('DB_NAME', 'aaha_rag_chatbot'));
define('DB_USER', env_string('DB_USER', 'aaha_app'));
define('DB_PASS', env_string('DB_PASS', ''));
define('DB_CONNECT_TIMEOUT', env_int('DB_CONNECT_TIMEOUT', 5, 1, 30));
define('DB_AUTO_SETUP', env_bool('DB_AUTO_SETUP', false));
define('DB_SSL_CA', env_string('DB_SSL_CA', ''));
define('DB_SSL_VERIFY_SERVER_CERT', env_bool('DB_SSL_VERIFY_SERVER_CERT', true));

define('OLLAMA_URL', rtrim(env_string('OLLAMA_URL', 'http://127.0.0.1:11434'), '/'));
define('OLLAMA_TIMEOUT', env_int('OLLAMA_TIMEOUT', 180, 10, 600));
define('OLLAMA_NUM_CTX', env_int('OLLAMA_NUM_CTX', 8192, 2048, 32768));
define('CHAT_MODEL', env_string('CHAT_MODEL', 'qwen3:4b'));
define('EMBED_MODEL', env_string('EMBED_MODEL', 'embeddinggemma'));

define('CHUNK_SIZE', env_int('CHUNK_SIZE', 900, 400, 2400));
define('CHUNK_OVERLAP', env_int('CHUNK_OVERLAP', 120, 0, 400));
define('TOP_K', env_int('TOP_K', 5, 1, 10));
define('MIN_RELEVANCE_SCORE', env_float('MIN_RELEVANCE_SCORE', 0.22, 0.0, 1.0));
define('VECTOR_WEIGHT', env_float('VECTOR_WEIGHT', 0.72, 0.0, 1.0));

define('MAX_MESSAGE_CHARS', env_int('MAX_MESSAGE_CHARS', 2000, 200, 10000));
define('HISTORY_LIMIT', env_int('HISTORY_LIMIT', 8, 0, 20));
define('RATE_LIMIT_PER_MINUTE', env_int('RATE_LIMIT_PER_MINUTE', 20, 1, 120));
define('CHAT_RETENTION_DAYS', env_int('CHAT_RETENTION_DAYS', 30, 1, 3650));
define('TRUSTED_PROXY_IPS', env_csv('TRUSTED_PROXY_IPS'));
define('HEALTH_TOKEN', env_string('HEALTH_TOKEN', ''));

/**
 * Fatal runtime configuration issues.
 *
 * @return array<string, string>
 */
function configuration_issues(): array
{
    $issues = [];
    if (!in_array(APP_ENV, ['development', 'test', 'production'], true)) {
        $issues['APP_ENV'] = 'APP_ENV must be development, test, or production.';
    }

    $url = APP_URL !== '' ? parse_url(APP_URL) : false;
    if (
        $url === false ||
        !isset($url['scheme'], $url['host']) ||
        !in_array(strtolower((string) $url['scheme']), ['http', 'https'], true)
    ) {
        $issues['APP_URL'] = 'APP_URL must be an absolute HTTP or HTTPS URL.';
    } elseif (
        APP_ENV === 'production' &&
        strtolower((string) $url['scheme']) !== 'https' &&
        !ALLOW_INSECURE_HTTP
    ) {
        $issues['APP_URL'] = 'Production APP_URL must use HTTPS.';
    } elseif (isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
        $issues['APP_URL'] = 'APP_URL cannot contain credentials, a query, or a fragment.';
    }

    if (
        strlen(APP_KEY) < 32 ||
        (
            APP_ENV === 'production' &&
            (
                str_contains(strtolower(APP_KEY), 'change') ||
                str_contains(strtolower(APP_KEY), 'replace')
            )
        )
    ) {
        $issues['APP_KEY'] = 'APP_KEY must be a unique random value of at least 32 characters.';
    }

    if (preg_match('/^[A-Za-z0-9_]+$/', DB_NAME) !== 1) {
        $issues['DB_NAME'] = 'DB_NAME contains unsupported characters.';
    }
    if (DB_USER === '') {
        $issues['DB_USER'] = 'DB_USER cannot be empty.';
    } elseif (APP_ENV === 'production' && strtolower(DB_USER) === 'root') {
        $issues['DB_USER'] = 'Production must use a restricted non-root database account.';
    }
    if (
        APP_ENV === 'production' &&
        (
            strlen(DB_PASS) < 12 ||
            str_contains(strtolower(DB_PASS), 'change') ||
            str_contains(strtolower(DB_PASS), 'replace')
        )
    ) {
        $issues['DB_PASS'] = 'Production DB_PASS must be a unique value of at least 12 characters.';
    }
    if (APP_ENV === 'production' && DB_AUTO_SETUP) {
        $issues['DB_AUTO_SETUP'] = 'DB_AUTO_SETUP must be false in production.';
    }

    $ollama = parse_url(OLLAMA_URL);
    if (
        $ollama === false ||
        !isset($ollama['scheme'], $ollama['host']) ||
        !in_array(strtolower((string) $ollama['scheme']), ['http', 'https'], true)
    ) {
        $issues['OLLAMA_URL'] = 'OLLAMA_URL must be an absolute HTTP or HTTPS URL.';
    }
    if (CHAT_MODEL === '' || EMBED_MODEL === '') {
        $issues['OLLAMA_MODELS'] = 'CHAT_MODEL and EMBED_MODEL are required.';
    }
    if (CHUNK_OVERLAP >= CHUNK_SIZE) {
        $issues['CHUNK_OVERLAP'] = 'CHUNK_OVERLAP must be smaller than CHUNK_SIZE.';
    }
    foreach (TRUSTED_PROXY_IPS as $proxyIp) {
        if (filter_var($proxyIp, FILTER_VALIDATE_IP) === false) {
            $issues['TRUSTED_PROXY_IPS'] = 'TRUSTED_PROXY_IPS must contain exact valid IP addresses.';
            break;
        }
    }
    if (DB_SSL_CA !== '' && !is_readable(DB_SSL_CA)) {
        $issues['DB_SSL_CA'] = 'DB_SSL_CA is not readable.';
    }
    if (
        APP_ENV === 'production' &&
        (
            strlen(HEALTH_TOKEN) < 32 ||
            str_contains(strtolower(HEALTH_TOKEN), 'change') ||
            str_contains(strtolower(HEALTH_TOKEN), 'replace')
        )
    ) {
        $issues['HEALTH_TOKEN'] = 'Production HEALTH_TOKEN must be a unique value of at least 32 characters.';
    } elseif (HEALTH_TOKEN !== '' && strlen(HEALTH_TOKEN) < 32) {
        $issues['HEALTH_TOKEN'] = 'HEALTH_TOKEN must be empty or at least 32 characters.';
    }

    return $issues;
}

if (function_exists('set_time_limit')) {
    @set_time_limit(OLLAMA_TIMEOUT + 30);
}
