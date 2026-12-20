<?php

declare(strict_types=1);

namespace App\AI;

use App\Database\Repositories\AiRepository;
use App\Logging\Logger;
use App\Security\RateLimiter;

/**
 * Multi-provider AI orchestrator enforcing strict per-user key isolation,
 * provider-specific rate limits, key testing, dynamic model discovery,
 * and automatic fallback across the owner's configured keys/providers.
 */
final class AIManager
{
    /** @var array<string, ProviderInterface> */
    private array $providers = [];

    /**
     * @param list<ProviderInterface> $providers
     * @param array<string, bool> $enabledMap
     */
    public function __construct(
        array $providers,
        private readonly array $enabledMap,
        private readonly AiRepository $aiRepo,
        private readonly RateLimiter $rateLimiter,
        private readonly Logger $logger,
        private readonly int $requestTimeout = 15,
        private readonly int $rateLimitPerMinute = 20
    ) {
        foreach ($providers as $provider) {
            $this->providers[$provider->slug()] = $provider;
        }
    }

    /** @return array<string, ProviderInterface> */
    public function getEnabledProviders(): array
    {
        $out = [];
        foreach ($this->providers as $slug => $provider) {
            if ($this->enabledMap[$slug] ?? true) {
                $out[$slug] = $provider;
            }
        }
        return $out;
    }

    public function getProvider(string $slug): ?ProviderInterface
    {
        $s = strtolower($slug);
        if (!($this->enabledMap[$s] ?? true)) {
            return null;
        }
        return $this->providers[$s] ?? null;
    }

    public function testUserKey(int $keyId, int $ownerUserId): bool
    {
        $meta = $this->aiRepo->getUserKeyMeta($keyId, $ownerUserId);
        if ($meta === null) {
            return false;
        }
        $provider = $this->getProvider((string) $meta['provider_slug']);
        if ($provider === null) {
            $this->aiRepo->updateKeyTestStatus($keyId, $ownerUserId, 'error');
            return false;
        }
        $rawKey = $this->aiRepo->getDecryptedKey($keyId, $ownerUserId);
        if ($rawKey === null) {
            $this->aiRepo->updateKeyTestStatus($keyId, $ownerUserId, 'error');
            return false;
        }

        $valid = $provider->testKey($rawKey);
        $this->aiRepo->updateKeyTestStatus($keyId, $ownerUserId, $valid ? 'valid' : 'invalid');
        return $valid;
    }

    /** @return list<string> */
    public function listModelsForKey(int $keyId, int $ownerUserId): array
    {
        $meta = $this->aiRepo->getUserKeyMeta($keyId, $ownerUserId);
        if ($meta === null) {
            return [];
        }
        $provider = $this->getProvider((string) $meta['provider_slug']);
        if ($provider === null) {
            return [];
        }
        $rawKey = $this->aiRepo->getDecryptedKey($keyId, $ownerUserId);
        if ($rawKey === null) {
            return [];
        }
        return $provider->listModels($rawKey);
    }

    /**
     * Executes a structured JSON completion using ONLY the authorized owner's keys,
     * falling back gracefully across that owner's enabled fallback keys on error or rate limit.
     *
     * @return array{ok: bool, content: string, provider: string, model: string, error: string|null, latency_ms: int}
     */
    public function completeForOwner(
        int $ownerUserId,
        string $systemPrompt,
        string $userPrompt,
        ?string $preferredProvider = null,
        ?int $preferredKeyId = null,
        ?string $preferredModel = null
    ): array {
        $keys = $this->aiRepo->getOrderedKeysForOwner($ownerUserId, $preferredProvider, $preferredKeyId);
        if ($keys === []) {
            return [
                'ok' => false,
                'content' => '',
                'provider' => (string) ($preferredProvider ?? 'none'),
                'model' => '',
                'error' => 'No enabled API keys available for authorized owner.',
                'latency_ms' => 0,
            ];
        }

        $lastError = 'All configured AI keys failed.';
        foreach ($keys as $row) {
            $provSlug = (string) $row['provider_slug'];
            $provider = $this->getProvider($provSlug);
            if ($provider === null) {
                continue;
            }

            $keyId = (int) $row['id'];
            if (!$this->rateLimiter->allow("ai:{$ownerUserId}:{$provSlug}:{$keyId}", $this->rateLimitPerMinute, 60)) {
                $lastError = 'Provider rate limit reached.';
                continue;
            }

            try {
                $apiKey = $this->aiRepo->decryptRowKey($row);
            } catch (\Throwable) {
                $this->aiRepo->recordKeyUsage($keyId, false);
                $lastError = 'Key decryption failed.';
                continue;
            }

            $model = ($preferredKeyId === $keyId && $preferredModel !== null && $preferredModel !== '')
                ? $preferredModel
                : (string) ($row['preferred_model'] ?? '');

            $res = $provider->completeJson($apiKey, $model, $systemPrompt, $userPrompt, $this->requestTimeout);
            $this->aiRepo->recordKeyUsage($keyId, $res['ok']);

            if ($res['ok']) {
                return [
                    'ok' => true,
                    'content' => $res['content'],
                    'provider' => $provSlug,
                    'model' => $res['model'],
                    'error' => null,
                    'latency_ms' => $res['latency_ms'],
                ];
            }

            $lastError = $res['error'] ?? 'Provider error';
            $this->logger->warning('AI provider attempt failed, trying fallback', [
                'provider' => $provSlug,
                'key_id' => $keyId,
                'error' => $lastError,
            ]);
        }

        return [
            'ok' => false,
            'content' => '',
            'provider' => (string) ($preferredProvider ?? 'none'),
            'model' => '',
            'error' => $lastError,
            'latency_ms' => 0,
        ];
    }
}
