<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/rag.php';

$defaultPath = __DIR__ . '/../knowledge/AAHA_Solutions_Knowledge_Base.txt';
$requestedPath = $argv[1] ?? $defaultPath;
$sourceLabel = trim($argv[2] ?? 'AAHA Solutions Knowledge Base');
$filePath = realpath($requestedPath);

if ($filePath === false || !is_file($filePath)) {
    fwrite(STDERR, "Knowledge-base file not found: {$requestedPath}\n");
    exit(1);
}

$filename = basename($filePath);
$fileType = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

try {
    echo "AAHA Solutions RAG indexer\n";
    echo "Source: {$filename}\n";

    $text = RAGPipeline::extractText($filePath, $fileType);
    $chunks = RAGPipeline::chunkDocument($text, 2500, CHUNK_OVERLAP);
    if ($chunks === []) {
        throw new RuntimeException('Chunking produced no usable content.');
    }

    echo 'Chunks: ' . count($chunks) . "\n";
    $pdo = get_db_connection();

    echo 'Embedding model: ' . EMBED_MODEL . "\n";
    echo "Generating embeddings";

    $contents = array_column($chunks, 'content');
    $vectors = EmbeddingGenerator::generateBatch($contents, 8);
    echo " done\n";

    if (count($vectors) !== count($chunks)) {
        throw new RuntimeException('Embedding count does not match chunk count.');
    }

    $pdo->beginTransaction();

    $documentStatement = $pdo->prepare(
        "INSERT INTO documents
            (filename, source_label, file_type, content_hash)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            id = LAST_INSERT_ID(id),
            source_label = VALUES(source_label),
            file_type = VALUES(file_type),
            content_hash = VALUES(content_hash),
            indexed_at = CURRENT_TIMESTAMP"
    );
    $documentStatement->execute([
        $filename,
        $sourceLabel !== '' ? $sourceLabel : 'AAHA Solutions Knowledge Base',
        $fileType,
        hash('sha256', $text),
    ]);
    $documentId = (int) $pdo->lastInsertId();

    $deleteStatement = $pdo->prepare('DELETE FROM document_chunks WHERE document_id = ?');
    $deleteStatement->execute([$documentId]);

    $chunkStatement = $pdo->prepare(
        "INSERT INTO document_chunks
            (document_id, chunk_index, section_title, chunk_content, content_hash)
         VALUES (?, ?, ?, ?, ?)"
    );
    $embeddingStatement = $pdo->prepare(
        "INSERT INTO embeddings (chunk_id, model, dimensions, embedding)
         VALUES (?, ?, ?, ?)"
    );

    foreach ($chunks as $index => $chunk) {
        $vector = $vectors[$index];
        $chunkStatement->execute([
            $documentId,
            $index,
            $chunk['section'],
            $chunk['content'],
            hash('sha256', $chunk['content']),
        ]);
        $chunkId = (int) $pdo->lastInsertId();

        $embeddingStatement->execute([
            $chunkId,
            EMBED_MODEL,
            count($vector),
            json_encode($vector, JSON_THROW_ON_ERROR),
        ]);
    }

    $pdo->commit();
    echo 'Indexed ' . count($chunks) . " grounded knowledge chunks successfully.\n";
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Indexing failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
