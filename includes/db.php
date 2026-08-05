<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/logger.php';

/**
 * @return array<int, mixed>
 */
function pdo_options(): array
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_TIMEOUT => DB_CONNECT_TIMEOUT,
    ];

    if (DB_SSL_CA !== '' && defined('PDO::MYSQL_ATTR_SSL_CA')) {
        $options[constant('PDO::MYSQL_ATTR_SSL_CA')] = DB_SSL_CA;
    }
    if (DB_SSL_CA !== '' && defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
        $options[constant('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')] =
            DB_SSL_VERIFY_SERVER_CERT;
    }
    if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
        $options[constant('PDO::MYSQL_ATTR_INIT_COMMAND')] =
            "SET time_zone = '+00:00', " .
            "SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'";
    }
    return $options;
}

function database_dsn(bool $includeDatabase): string
{
    $dsn = sprintf(
        'mysql:host=%s;port=%d;',
        DB_HOST,
        DB_PORT
    );
    if ($includeDatabase) {
        $dsn .= 'dbname=' . DB_NAME . ';';
    }
    return $dsn . 'charset=utf8mb4';
}

function connect_application_database(): PDO
{
    return new PDO(database_dsn(true), DB_USER, DB_PASS, pdo_options());
}

function get_db_connection(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    try {
        if (DB_AUTO_SETUP) {
            $pdo = setup_database();
        } else {
            $pdo = connect_application_database();
            assert_schema_ready($pdo);
        }
        return $pdo;
    } catch (Throwable $exception) {
        app_log('error', 'database_connection_failed', [
            'exception' => get_class($exception),
            'code' => (string) $exception->getCode(),
        ]);
        throw new RuntimeException(
            'Database unavailable. Run the setup command and verify the database settings.',
            0,
            $exception
        );
    }
}

/**
 * CLI/bootstrap operation. Normal production web requests never call this when
 * DB_AUTO_SETUP=false, allowing the web application to use a restricted DB
 * account without CREATE DATABASE or CREATE TABLE permissions.
 */
function setup_database(): PDO
{
    if (preg_match('/^[A-Za-z0-9_]+$/', DB_NAME) !== 1) {
        throw new RuntimeException('DB_NAME contains unsupported characters.');
    }

    $server = new PDO(database_dsn(false), DB_USER, DB_PASS, pdo_options());
    $server->exec(
        'CREATE DATABASE IF NOT EXISTS `' . DB_NAME .
        '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    );

    $pdo = connect_application_database();
    ensure_schema($pdo);
    return $pdo;
}

function assert_schema_ready(PDO $pdo): void
{
    try {
        $statement = $pdo->prepare(
            "SELECT meta_value FROM app_metadata WHERE meta_key = 'schema_version'"
        );
        $statement->execute();
        $version = (string) $statement->fetchColumn();
    } catch (Throwable $exception) {
        throw new RuntimeException('Database schema is not initialized.', 0, $exception);
    }

    if ($version !== SCHEMA_VERSION) {
        throw new RuntimeException(
            'Database schema version mismatch. Expected ' . SCHEMA_VERSION . '.'
        );
    }
}

function ensure_schema(PDO $pdo): void
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS app_metadata (
            meta_key VARCHAR(100) PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS documents (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            filename VARCHAR(255) NOT NULL,
            source_label VARCHAR(255) NOT NULL DEFAULT 'AAHA Solutions Knowledge Base',
            file_type VARCHAR(20) NOT NULL,
            content_hash CHAR(64) NOT NULL,
            indexed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_documents_filename (filename)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS document_chunks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            document_id INT UNSIGNED NOT NULL,
            chunk_index INT UNSIGNED NOT NULL,
            section_title VARCHAR(255) NOT NULL DEFAULT '',
            chunk_content MEDIUMTEXT NOT NULL,
            content_hash CHAR(64) NOT NULL,
            UNIQUE KEY uq_document_chunk (document_id, chunk_index),
            KEY idx_document_chunks_document (document_id),
            CONSTRAINT fk_chunks_document
                FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS embeddings (
            chunk_id BIGINT UNSIGNED PRIMARY KEY,
            model VARCHAR(120) NOT NULL,
            dimensions INT UNSIGNED NOT NULL,
            embedding LONGTEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_embeddings_model (model),
            CONSTRAINT fk_embeddings_chunk
                FOREIGN KEY (chunk_id) REFERENCES document_chunks(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS chat_sessions (
            id VARCHAR(90) PRIMARY KEY,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_chat_sessions_updated (updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS chat_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            session_id VARCHAR(90) NOT NULL,
            sender ENUM('user', 'ai') NOT NULL,
            message MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_chat_messages_session (session_id, id),
            CONSTRAINT fk_messages_session
                FOREIGN KEY (session_id) REFERENCES chat_sessions(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS rate_limits (
            client_key CHAR(64) PRIMARY KEY,
            window_started DATETIME NOT NULL,
            request_count SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            KEY idx_rate_limits_window (window_started)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }

    ensure_index($pdo, 'embeddings', 'idx_embeddings_model', 'model');
    ensure_index($pdo, 'chat_sessions', 'idx_chat_sessions_updated', 'updated_at');
    ensure_index($pdo, 'rate_limits', 'idx_rate_limits_window', 'window_started');

    $metadata = $pdo->prepare(
        "INSERT INTO app_metadata (meta_key, meta_value)
         VALUES ('schema_version', ?)
         ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)"
    );
    $metadata->execute([SCHEMA_VERSION]);
}

function ensure_index(PDO $pdo, string $table, string $index, string $columns): void
{
    if (
        preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1 ||
        preg_match('/^[A-Za-z0-9_]+$/', $index) !== 1 ||
        preg_match('/^[A-Za-z0-9_]+(?:,\s*[A-Za-z0-9_]+)*$/', $columns) !== 1
    ) {
        throw new RuntimeException('Unsupported schema identifier.');
    }

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.statistics
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND index_name = ?'
    );
    $statement->execute([$table, $index]);
    if ((int) $statement->fetchColumn() === 0) {
        $pdo->exec(
            'ALTER TABLE `' . $table . '` ADD INDEX `' . $index . '` (' . $columns . ')'
        );
    }
}

function create_or_touch_session(PDO $pdo, string $sessionId): void
{
    $statement = $pdo->prepare(
        'INSERT INTO chat_sessions (id) VALUES (?)
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
    );
    $statement->execute([$sessionId]);
}

function knowledge_index_ready(PDO $pdo): bool
{
    $statement = $pdo->prepare(
        'SELECT
            (SELECT COUNT(*) FROM document_chunks) AS chunks,
            (SELECT COUNT(*) FROM embeddings WHERE model = ?) AS embeddings_count'
    );
    $statement->execute([EMBED_MODEL]);
    $row = $statement->fetch();
    $chunks = (int) ($row['chunks'] ?? 0);
    return $chunks > 0 && (int) ($row['embeddings_count'] ?? 0) === $chunks;
}

function allow_request(PDO $pdo, string $clientKey): bool
{
    $statement = $pdo->prepare(
        "INSERT INTO rate_limits (client_key, window_started, request_count)
         VALUES (?, NOW(), 1)
         ON DUPLICATE KEY UPDATE
            request_count = IF(
                window_started < DATE_SUB(NOW(), INTERVAL 1 MINUTE),
                1,
                IF(request_count < 65535, request_count + 1, request_count)
            ),
            window_started = IF(
                window_started < DATE_SUB(NOW(), INTERVAL 1 MINUTE),
                NOW(),
                window_started
            )"
    );
    $statement->execute([$clientKey]);

    $check = $pdo->prepare(
        'SELECT request_count FROM rate_limits WHERE client_key = ?'
    );
    $check->execute([$clientKey]);
    return (int) $check->fetchColumn() <= RATE_LIMIT_PER_MINUTE;
}

/**
 * @return array{sessions: int, rate_limits: int}
 */
function cleanup_expired_data(PDO $pdo): array
{
    $days = max(1, CHAT_RETENTION_DAYS);
    $sessions = $pdo->exec(
        'DELETE FROM chat_sessions
         WHERE updated_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $days . ' DAY)'
    );
    $limits = $pdo->exec(
        'DELETE FROM rate_limits
         WHERE window_started < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)'
    );
    return [
        'sessions' => $sessions === false ? 0 : $sessions,
        'rate_limits' => $limits === false ? 0 : $limits,
    ];
}
