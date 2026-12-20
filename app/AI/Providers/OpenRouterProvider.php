<?php

declare(strict_types=1);

namespace App\AI\Providers;

use App\AI\ProviderInterface;

/**
 * Official OpenRouter API provider (openrouter.ai/api/v1).
 * Dynamically discovers available models via GET /models.
 */
final class OpenRouterProvider implements ProviderInterface
{
    private const BASE_URL = 'https://openrouter.ai/api/v1';

    public function __construct(
        private readonly string $appUrl = '',
        private readonly string $appName = 'Sentinel AI Guard'
    ) {}

    public function slug(): string
    {
        return 'openrouter';
    }

    public function label(): string
    {
        return 'OpenRouter';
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

        $models = ['openrouter/free'];
        foreach ($data['data'] as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }
            $id = (string) $item['id'];
            $models[] = $id;
            if (count($models) >= 25) {
                break;
            }
        }
        return array_values(array_unique($models));
    }

    public function testKey(string $apiKey): bool
    {
        // OpenRouter exposes /auth/key for verifying key validity
        $ch = curl_init(self::BASE_URL . '/auth/key');
        if ($ch === false) {
            return false;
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

        return $body !== false && $code >= 200 && $code < 300;
    }

    public function completeJson(string $apiKey, string $model, string $systemPrompt, string $userPrompt, int $timeoutSec = 15): array
    {
        $start = (int) round(microtime(true) * 1000);
        if ($model === '') {
            $model = 'openrouter/free';
        }

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
            'X-Title: ' . $this->appName,
        ];
        if ($this->appUrl !== '') {
            $headers[] = 'HTTP-Referer: ' . $this->appUrl;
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
            CURLOPT_HTTPHEADER => $headers,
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
            'error' => $text === '' ? 'Empty OpenRouter response' : null,
            'latency_ms' => $latency,
        ];
    }
}
