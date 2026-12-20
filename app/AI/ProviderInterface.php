<?php

declare(strict_types=1);

namespace App\AI;

interface ProviderInterface
{
    public function slug(): string;

    public function label(): string;

    /**
     * Dynamically fetches currently available models from the provider's official API.
     *
     * @return list<string>
     */
    public function listModels(string $apiKey): array;

    /**
     * Validates an API key against the provider's official API.
     */
    public function testKey(string $apiKey): bool;

    /**
     * Sends a system + user prompt requesting JSON output.
     *
     * @return array{ok: bool, content: string, model: string, error: string|null, latency_ms: int}
     */
    public function completeJson(string $apiKey, string $model, string $systemPrompt, string $userPrompt, int $timeoutSec = 15): array;
}
