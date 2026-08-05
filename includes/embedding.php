<?php
declare(strict_types=1);

require_once __DIR__ . '/ollama.php';

final class EmbeddingGenerator
{
    /**
     * @return list<float>
     */
    public static function generate(string $text): array
    {
        $vectors = OllamaClient::embed($text);
        if (count($vectors) !== 1) {
            throw new OllamaException('Ollama did not return one embedding.');
        }
        return self::validateVector($vectors[0]);
    }

    /**
     * @param list<string> $texts
     * @return list<list<float>>
     */
    public static function generateBatch(array $texts, int $batchSize = 8): array
    {
        if ($texts === []) {
            return [];
        }

        $result = [];
        foreach (array_chunk($texts, max(1, $batchSize)) as $batch) {
            $vectors = OllamaClient::embed(array_values($batch));
            if (count($vectors) !== count($batch)) {
                throw new OllamaException('Embedding count did not match the input count.');
            }
            foreach ($vectors as $vector) {
                $result[] = self::validateVector($vector);
            }
        }
        return $result;
    }

    /**
     * @param mixed $vector
     * @return list<float>
     */
    private static function validateVector(mixed $vector): array
    {
        if (!is_array($vector) || $vector === []) {
            throw new OllamaException('Ollama returned an invalid embedding vector.');
        }

        $validated = [];
        foreach ($vector as $value) {
            if (!is_numeric($value)) {
                throw new OllamaException('Embedding vector contains a non-numeric value.');
            }
            $float = (float) $value;
            if (!is_finite($float)) {
                throw new OllamaException('Embedding vector contains a non-finite value.');
            }
            $validated[] = $float;
        }
        return $validated;
    }
}
