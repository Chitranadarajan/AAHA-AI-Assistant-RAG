<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/logger.php';

final class OllamaException extends RuntimeException
{
}

final class OllamaClient
{
    /**
     * @param string|list<string> $input
     * @return list<list<float>>
     */
    public static function embed(string|array $input): array
    {
        $result = self::request('POST', '/api/embed', [
            'model' => EMBED_MODEL,
            'input' => $input,
            'truncate' => true,
            'keep_alive' => '10m',
        ]);

        if (!isset($result['embeddings']) || !is_array($result['embeddings'])) {
            throw new OllamaException('Ollama returned an invalid embedding response.');
        }

        /** @var list<list<float>> $embeddings */
        $embeddings = $result['embeddings'];
        return $embeddings;
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     */
    public static function chat(array $messages): string
    {
        $result = self::request('POST', '/api/chat', [
            'model' => CHAT_MODEL,
            'messages' => $messages,
            'stream' => false,
            'think' => false,
            'keep_alive' => '10m',
            'options' => [
                'temperature' => 0.1,
                'top_p' => 0.85,
                'num_ctx' => OLLAMA_NUM_CTX,
                'num_predict' => 600,
            ],
        ]);

        $content = $result['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new OllamaException('Ollama returned an empty chat response.');
        }

        return trim($content);
    }

    /**
     * @return array{
     *   reachable: bool,
     *   chat_model: bool,
     *   embed_model: bool,
     *   models: list<string>,
     *   error?: string
     * }
     */
    public static function status(): array
    {
        try {
            $result = self::request('GET', '/api/tags', null, 5);
            $models = [];

            foreach (($result['models'] ?? []) as $model) {
                if (is_array($model) && isset($model['name']) && is_string($model['name'])) {
                    $models[] = $model['name'];
                }
            }

            return [
                'reachable' => true,
                'chat_model' => self::hasModel($models, CHAT_MODEL),
                'embed_model' => self::hasModel($models, EMBED_MODEL),
                'models' => $models,
            ];
        } catch (Throwable $exception) {
            return [
                'reachable' => false,
                'chat_model' => false,
                'embed_model' => false,
                'models' => [],
                'error' => 'Ollama is not reachable.',
            ];
        }
    }

    /**
     * @param list<string> $models
     */
    private static function hasModel(array $models, string $configured): bool
    {
        foreach ($models as $model) {
            if ($model === $configured) {
                return true;
            }
            if (!str_contains($configured, ':') && str_starts_with($model, $configured . ':')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private static function request(
        string $method,
        string $path,
        ?array $payload = null,
        ?int $timeout = null
    ): array {
        if (!extension_loaded('curl')) {
            throw new OllamaException('The PHP cURL extension is required.');
        }

        $handle = curl_init(OLLAMA_URL . $path);
        if ($handle === false) {
            throw new OllamaException('Could not initialize an Ollama request.');
        }

        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout ?? OLLAMA_TIMEOUT,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[constant('CURLOPT_PROTOCOLS')] =
                constant('CURLPROTO_HTTP') | constant('CURLPROTO_HTTPS');
        }

        if ($payload !== null) {
            $encoded = json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
            $options[CURLOPT_POSTFIELDS] = $encoded;
            $options[CURLOPT_HTTPHEADER] = [
                'Accept: application/json',
                'Content-Type: application/json',
            ];
        }

        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $curlCode = curl_errno($handle);
        curl_close($handle);

        if ($response === false) {
            app_log('warning', 'ollama_connection_failed', [
                'curl_code' => (string) $curlCode,
            ]);
            throw new OllamaException('Could not connect to Ollama.');
        }

        try {
            $decoded = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            app_log('warning', 'ollama_invalid_json', [
                'http_status' => $status,
            ]);
            throw new OllamaException('Ollama returned an invalid response.', 0, $exception);
        }

        if ($status < 200 || $status >= 300) {
            app_log('warning', 'ollama_http_error', [
                'http_status' => $status,
            ]);
            throw new OllamaException('Ollama request failed. Check that the configured model is installed.');
        }

        if (!is_array($decoded)) {
            throw new OllamaException('Ollama returned an invalid response.');
        }

        return $decoded;
    }
}
