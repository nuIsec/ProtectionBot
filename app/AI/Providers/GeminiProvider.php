<?php

declare(strict_types=1);

namespace App\AI\Providers;

use App\AI\ProviderInterface;

/**
 * Official Google Gemini API provider (generativelanguage.googleapis.com/v1beta).
 * Dynamically discovers available generateContent models — zero obsolete hardcoded IDs.
 */
final class GeminiProvider implements ProviderInterface
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    public function slug(): string
    {
        return 'gemini';
    }

    public function label(): string
    {
        return 'Google Gemini';
    }

    public function listModels(string $apiKey): array
    {
        $ch = curl_init(self::BASE_URL . '/models?pageSize=50');
        if ($ch === false) {
            return [];
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['x-goog-api-key: ' . $apiKey],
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
        if (!is_array($data) || !isset($data['models']) || !is_array($data['models'])) {
            return [];
        }

        $models = [];
        foreach ($data['models'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $methods = $item['supportedGenerationMethods'] ?? [];
            if (!is_array($methods) || !in_array('generateContent', $methods, true)) {
                continue;
            }
            $name = (string) ($item['name'] ?? '');
            $id = str_starts_with($name, 'models/') ? substr($name, 7) : $name;
            if ($id !== '' && str_starts_with($id, 'gemini')) {
                $models[] = $id;
            }
        }

        // Prefer flash/latest general-purpose models first for low-latency moderation
        usort($models, static function (string $a, string $b): int {
            $aFlash = str_contains($a, 'flash') ? 0 : 1;
            $bFlash = str_contains($b, 'flash') ? 0 : 1;
            return ($aFlash <=> $bFlash) ?: strcmp($b, $a);
        });

        return array_values(array_unique(array_slice($models, 0, 25)));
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
        if ($model === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $model)) {
            return ['ok' => false, 'content' => '', 'model' => $model, 'error' => 'No available Gemini model discovered.', 'latency_ms' => 0];
        }

        $url = self::BASE_URL . "/models/{$model}:generateContent";
        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json',
                'maxOutputTokens' => 512,
            ],
        ];

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'content' => '', 'model' => $model, 'error' => 'cURL init failed', 'latency_ms' => 0];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $apiKey,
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
            return [
                'ok' => false,
                'content' => '',
                'model' => $model,
                'error' => $err !== '' ? $err : "HTTP {$code}",
                'latency_ms' => $latency,
            ];
        }

        $data = json_decode((string) $body, true);
        $text = (string) ($data['candidates'][0]['content']['parts'][0]['text'] ?? '');
        return [
            'ok' => $text !== '',
            'content' => $text,
            'model' => $model,
            'error' => $text === '' ? 'Empty Gemini response' : null,
            'latency_ms' => $latency,
        ];
    }
}
