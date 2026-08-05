USE aaha_rag_chatbot;

CREATE TABLE IF NOT EXISTS app_metadata (
    meta_key VARCHAR(100) PRIMARY KEY,
    meta_value VARCHAR(255) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @migration_sql = IF(
    (
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'embeddings'
          AND index_name = 'idx_embeddings_model'
    ) = 0,
    'ALTER TABLE embeddings ADD KEY idx_embeddings_model (model)',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
    (
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'chat_sessions'
          AND index_name = 'idx_chat_sessions_updated'
    ) = 0,
    'ALTER TABLE chat_sessions ADD KEY idx_chat_sessions_updated (updated_at)',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
    (
        SELECT COUNT(*)
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'rate_limits'
          AND index_name = 'idx_rate_limits_window'
    ) = 0,
    'ALTER TABLE rate_limits ADD KEY idx_rate_limits_window (window_started)',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

INSERT INTO app_metadata (meta_key, meta_value)
VALUES ('schema_version', '2')
ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value);
