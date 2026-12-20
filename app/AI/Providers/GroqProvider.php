<?php

declare(strict_types=1);

namespace App\AI\Providers;

use App\AI\ProviderInterface;

/**
 * Official Groq OpenAI-compatible provider (api.groq.com/openai/v1).
 * Dynamically discovers available models via GET /models.
 */
final class GroqProvider implements ProviderInterface
{
    private const BASE_URL = 'https://api.groq.com/openai/v1';

    public function slug(): string
    {
        return 'groq';
    }

    public function label(): string
    {
        return 'Groq';
    }

    public function listModels(string $apiKey): array
    {
        $ch = curl_init(self::BASE_URL . '/models');
        if ($ch === false) {
            return [];
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            return [];
        }

        $data = json_decode((string) $body, true);
        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            return [];
        }

        $models = [];
        foreach ($data['data'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || str_contains($id, 'whisper') || str_contains($id, 'tts') || str_contains($id, 'guard')) {
                continue;
            }
            $models[] = $id;
        }
        sort($models, SORT_STRING);
        return array_values(array_slice($models, 0, 25));
    }

    public function testKey(string $apiKey): bool
    {
        return $this->listModels($apiKey) !== [];
    }

    public function completeJson(string $apiKey, string $model, string $systemPrompt, string $userPrompt, int $timeoutSec = 15): array
    {
        $start = (int) round(microtime(true) * 1000);
        if ($model === '') {
            $available = $this->listModels($apiKey);
            $model = $available[0] ?? '';
        }
        if ($model === '') {
            return ['ok' => false, 'content' => '', 'model' => '', 'error' => 'No available Groq model discovered.', 'latency_ms' => 0];
        }

        $payload = [
            'model' => $model,
            'temperature' => 0.1,
            'max_tokens' => 512,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        $ch = curl_init(self::BASE_URL . '/chat/completions');
        if ($ch === false) {
            return ['ok' => false, 'content' => '', 'model' => $model, 'error' => 'cURL init failed', 'latency_ms' => 0];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $latency = (int) round(microtime(true) * 1000) - $start;

        if ($body === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'content' => '', 'model' => $model, 'error' => $err !== '' ? $err : "HTTP {$code}", 'latency_ms' => $latency];
        }

        $data = json_decode((string) $body, true);
        $text = (string) ($data['choices'][0]['message']['content'] ?? '');
        return [
            'ok' => $text !== '',
            'content' => $text,
            'model' => $model,
            'error' => $text === '' ? 'Empty Groq response' : null,
            'latency_ms' => $latency,
        ];
    }
}
