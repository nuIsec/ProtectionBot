<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;
use App\Security\Crypto;

/**
 * Stores and retrieves encrypted user-owned AI API keys, group AI configs,
 * assignments, permissions, logs, and escalation cases.
 * Strictly isolates credentials per owner_user_id.
 */
final class AiRepository
{
    public const GROUP_AI_COLUMNS = [
        'is_enabled', 'mode', 'personality', 'strictness', 'allowed_topics', 'prohibited_content',
        'custom_rules', 'warning_style', 'response_language', 'min_confidence', 'auto_delete',
        'auto_warn', 'max_warnings', 'mute_duration_minutes', 'ban_after_warnings', 'exempt_admins',
        'mod_insults', 'mod_spam', 'mod_scam', 'mod_hate', 'mod_nsfw', 'mod_offtopic',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly Crypto $crypto
    ) {}

    public function addKey(int $ownerUserId, string $provider, string $rawApiKey, string $label = '', ?string $preferredModel = null): int
    {
        $encrypted = $this->crypto->encrypt($rawApiKey);
        $fingerprint = $this->crypto->fingerprint($rawApiKey);
        $last4 = substr($rawApiKey, -4);
        $safeLabel = mb_substr(trim($label) !== '' ? trim($label) : strtoupper($provider) . ' •••' . $last4, 0, 80, 'UTF-8');

        $existingCount = (int) ($this->db->fetchColumn(
            'SELECT COUNT(*) FROM `ai_api_keys` WHERE `owner_user_id` = :owner',
            [':owner' => $ownerUserId]
        ) ?? 0);
        $isDefault = $existingCount === 0 ? 1 : 0;

        $this->db->execute(
            'INSERT INTO `ai_api_keys`
                (`owner_user_id`, `provider_slug`, `label`, `api_key_encrypted`, `key_fingerprint`, `key_last4`, `preferred_model`, `is_enabled`, `is_default`)
             VALUES (:owner, :prov, :label, :enc, :fp, :last4, :model, 1, :def)',
            [
                ':owner' => $ownerUserId,
                ':prov' => strtolower($provider),
                ':label' => $safeLabel,
                ':enc' => $encrypted,
                ':fp' => $fingerprint,
                ':last4' => $last4,
                ':model' => $preferredModel,
                ':def' => $isDefault,
            ]
        );
        return $this->db->lastInsertId();
    }

    /**
     * Lists metadata only — NEVER returns plaintext or encrypted API key material.
     *
     * @return list<array<string, mixed>>
     */
    public function listUserKeys(int $ownerUserId, ?string $provider = null): array
    {
        $sql = 'SELECT `id`, `owner_user_id`, `provider_slug`, `label`, `key_last4`, `preferred_model`,
                       `is_enabled`, `is_default`, `is_fallback`, `fallback_priority`,
                       `last_tested_at`, `last_test_status`, `last_used_at`, `total_requests`, `failed_requests`, `created_at`
                FROM `ai_api_keys`
                WHERE `owner_user_id` = :owner';
        $params = [':owner' => $ownerUserId];
        if ($provider !== null) {
            $sql .= ' AND `provider_slug` = :prov';
            $params[':prov'] = strtolower($provider);
        }
        $sql .= ' ORDER BY `is_default` DESC, `fallback_priority` ASC, `id` DESC';
        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Ownership-verified metadata lookup.
     *
     * @return array<string, mixed>|null
     */
    public function getUserKeyMeta(int $keyId, int $ownerUserId): ?array
    {
        return $this->db->fetchOne(
            'SELECT `id`, `owner_user_id`, `provider_slug`, `label`, `key_last4`, `preferred_model`,
                    `is_enabled`, `is_default`, `is_fallback`, `fallback_priority`,
                    `last_tested_at`, `last_test_status`, `total_requests`, `failed_requests`, `created_at`
             FROM `ai_api_keys`
             WHERE `id` = :id AND `owner_user_id` = :owner',
            [':id' => $keyId, ':owner' => $ownerUserId]
        );
    }

    /**
     * Returns decrypted API key strictly scoped to its owner. NEVER log or expose return value.
     */
    public function getDecryptedKey(int $keyId, int $ownerUserId): ?string
    {
        $enc = $this->db->fetchColumn(
            'SELECT `api_key_encrypted` FROM `ai_api_keys` WHERE `id` = :id AND `owner_user_id` = :owner',
            [':id' => $keyId, ':owner' => $ownerUserId]
        );
        if (!is_string($enc) || $enc === '') {
            return null;
        }
        return $this->crypto->decrypt($enc);
    }

    /**
     * Returns ordered fallback chain of enabled keys for a specific owner.
     *
     * @return list<array<string, mixed>>
     */
    public function getOrderedKeysForOwner(int $ownerUserId, ?string $preferredProvider = null, ?int $preferredKeyId = null): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM `ai_api_keys` WHERE `owner_user_id` = :owner AND `is_enabled` = 1
             ORDER BY `is_default` DESC, `is_fallback` DESC, `fallback_priority` ASC, `id` ASC',
            [':owner' => $ownerUserId]
        );

        usort($rows, static function (array $a, array $b) use ($preferredProvider, $preferredKeyId): int {
            $aPrefKey = ($preferredKeyId !== null && (int) $a['id'] === $preferredKeyId) ? 0 : 1;
            $bPrefKey = ($preferredKeyId !== null && (int) $b['id'] === $preferredKeyId) ? 0 : 1;
            if ($aPrefKey !== $bPrefKey) {
                return $aPrefKey <=> $bPrefKey;
            }
            if ($preferredProvider !== null) {
                $aProv = ($a['provider_slug'] === $preferredProvider) ? 0 : 1;
                $bProv = ($b['provider_slug'] === $preferredProvider) ? 0 : 1;
                if ($aProv !== $bProv) {
                    return $aProv <=> $bProv;
                }
            }
            return ((int) $b['is_default'] <=> (int) $a['is_default'])
                ?: ((int) $b['is_fallback'] <=> (int) $a['is_fallback'])
                ?: ((int) $a['fallback_priority'] <=> (int) $b['fallback_priority']);
        });

        return $rows;
    }

    public function decryptRowKey(array $row): string
    {
        return $this->crypto->decrypt((string) ($row['api_key_encrypted'] ?? ''));
    }

    public function toggleKeyEnabled(int $keyId, int $ownerUserId): ?bool
    {
        $meta = $this->getUserKeyMeta($keyId, $ownerUserId);
        if ($meta === null) {
            return null;
        }
        $next = ((int) $meta['is_enabled']) === 1 ? 0 : 1;
        $this->db->execute(
            'UPDATE `ai_api_keys` SET `is_enabled` = :e WHERE `id` = :id AND `owner_user_id` = :owner',
            [':e' => $next, ':id' => $keyId, ':owner' => $ownerUserId]
        );
        return $next === 1;
    }

    public function setDefaultKey(int $keyId, int $ownerUserId): bool
    {
        $meta = $this->getUserKeyMeta($keyId, $ownerUserId);
        if ($meta === null) {
            return false;
        }
        $this->db->transaction(function () use ($keyId, $ownerUserId): void {
            $this->db->execute('UPDATE `ai_api_keys` SET `is_default` = 0 WHERE `owner_user_id` = :owner', [':owner' => $ownerUserId]);
            $this->db->execute('UPDATE `ai_api_keys` SET `is_default` = 1, `is_enabled` = 1 WHERE `id` = :id AND `owner_user_id` = :owner', [':id' => $keyId, ':owner' => $ownerUserId]);
        });
        return true;
    }

    public function toggleFallbackKey(int $keyId, int $ownerUserId): ?bool
    {
        $meta = $this->getUserKeyMeta($keyId, $ownerUserId);
        if ($meta === null) {
            return null;
        }
        $next = ((int) $meta['is_fallback']) === 1 ? 0 : 1;
        $this->db->execute(
            'UPDATE `ai_api_keys` SET `is_fallback` = :f WHERE `id` = :id AND `owner_user_id` = :owner',
            [':f' => $next, ':id' => $keyId, ':owner' => $ownerUserId]
        );
        return $next === 1;
    }

    public function setKeyModel(int $keyId, int $ownerUserId, string $modelId): void
    {
        $this->db->execute(
            'UPDATE `ai_api_keys` SET `preferred_model` = :m WHERE `id` = :id AND `owner_user_id` = :owner',
            [':m' => substr($modelId, 0, 120), ':id' => $keyId, ':owner' => $ownerUserId]
        );
    }

    public function updateKeyTestStatus(int $keyId, int $ownerUserId, string $status): void
    {
        $allowed = ['untested', 'valid', 'invalid', 'error'];
        if (!in_array($status, $allowed, true)) {
            $status = 'error';
        }
        $this->db->execute(
            'UPDATE `ai_api_keys` SET `last_test_status` = :st, `last_tested_at` = UTC_TIMESTAMP() WHERE `id` = :id AND `owner_user_id` = :owner',
            [':st' => $status, ':id' => $keyId, ':owner' => $ownerUserId]
        );
    }

    public function recordKeyUsage(int $keyId, bool $success): void
    {
        $this->db->execute(
            'UPDATE `ai_api_keys` SET `total_requests` = `total_requests` + 1, `failed_requests` = `failed_requests` + :f, `last_used_at` = UTC_TIMESTAMP() WHERE `id` = :id',
            [':f' => $success ? 0 : 1, ':id' => $keyId]
        );
    }

    public function deleteKey(int $keyId, int $ownerUserId): bool
    {
        $deleted = $this->db->execute(
            'DELETE FROM `ai_api_keys` WHERE `id` = :id AND `owner_user_id` = :owner',
            [':id' => $keyId, ':owner' => $ownerUserId]
        );
        // Detach any group assignments that pointed specifically to the deleted key
        if ($deleted > 0) {
            $this->db->execute(
                'UPDATE `ai_group_assignments` SET `api_key_id` = NULL WHERE `api_key_id` = :kid AND `authorized_key_owner_id` = :owner',
                [':kid' => $keyId, ':owner' => $ownerUserId]
            );
        }
        return $deleted > 0;
    }

    // ---- Per-group AI Settings & Assignment ----

    /** @return array<string, mixed> */
    public function getGroupSettings(int $chatId): array
    {
        return $this->db->fetchOne('SELECT * FROM `ai_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]) ?? [];
    }

    public function updateGroupField(int $chatId, string $column, mixed $value): bool
    {
        if (!in_array($column, self::GROUP_AI_COLUMNS, true)) {
            return false;
        }
        $this->db->execute("UPDATE `ai_settings` SET `{$column}` = :val WHERE `chat_id` = :cid", [':val' => $value, ':cid' => $chatId]);
        return true;
    }

    public function toggleGroupField(int $chatId, string $column): ?bool
    {
        if (!in_array($column, self::GROUP_AI_COLUMNS, true)) {
            return null;
        }
        $curr = $this->db->fetchColumn("SELECT `{$column}` FROM `ai_settings` WHERE `chat_id` = :cid", [':cid' => $chatId]);
        if ($curr === false || $curr === null) {
            return null;
        }
        $next = ((int) $curr) === 1 ? 0 : 1;
        $this->updateGroupField($chatId, $column, $next);
        return $next === 1;
    }

    /** @return array<string, mixed>|null */
    public function getGroupAssignment(int $chatId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `ai_group_assignments` WHERE `chat_id` = :cid', [':cid' => $chatId]);
    }

    public function assignGroupAi(int $chatId, int $keyOwnerId, string $provider, ?int $apiKeyId, ?string $modelId, int $assignedBy): void
    {
        $this->db->execute(
            'INSERT INTO `ai_group_assignments` (`chat_id`, `authorized_key_owner_id`, `api_key_id`, `provider_slug`, `model_id`, `assigned_by`)
             VALUES (:cid, :owner, :kid, :prov, :model, :by)
             ON DUPLICATE KEY UPDATE
                `authorized_key_owner_id` = VALUES(`authorized_key_owner_id`),
                `api_key_id` = VALUES(`api_key_id`),
                `provider_slug` = VALUES(`provider_slug`),
                `model_id` = VALUES(`model_id`),
                `assigned_by` = VALUES(`assigned_by`)',
            [
                ':cid' => $chatId,
                ':owner' => $keyOwnerId,
                ':kid' => $apiKeyId,
                ':prov' => strtolower($provider),
                ':model' => $modelId,
                ':by' => $assignedBy,
            ]
        );
    }

    // ---- AI Permissions (Selected Moderators mode) ----

    public function hasExplicitAiPermission(int $chatId, int $userId, string $capability = 'can_request_moderation'): bool
    {
        $allowed = ['can_request_moderation', 'can_delete', 'can_warn', 'can_mute', 'can_ban', 'can_restrict_media', 'can_restrict_links'];
        if (!in_array($capability, $allowed, true)) {
            return false;
        }
        $val = $this->db->fetchColumn(
            "SELECT `{$capability}` FROM `ai_permissions` WHERE `chat_id` = :cid AND `user_id` = :uid",
            [':cid' => $chatId, ':uid' => $userId]
        );
        return (int) ($val ?? 0) === 1;
    }

    public function grantAiPermission(int $chatId, int $userId, int $grantedBy, bool $canBan = false): void
    {
        $this->db->execute(
            'INSERT INTO `ai_permissions` (`chat_id`, `user_id`, `can_request_moderation`, `can_delete`, `can_warn`, `can_mute`, `can_ban`, `can_restrict_media`, `can_restrict_links`, `granted_by`)
             VALUES (:cid, :uid, 1, 1, 1, 1, :ban, 1, 1, :by)
             ON DUPLICATE KEY UPDATE `can_request_moderation` = 1, `can_ban` = VALUES(`can_ban`)',
            [':cid' => $chatId, ':uid' => $userId, ':ban' => $canBan ? 1 : 0, ':by' => $grantedBy]
        );
    }

    public function revokeAiPermission(int $chatId, int $userId): void
    {
        $this->db->execute('DELETE FROM `ai_permissions` WHERE `chat_id` = :cid AND `user_id` = :uid', [':cid' => $chatId, ':uid' => $userId]);
    }

    /** @return list<array<string, mixed>> */
    public function listAiPermissions(int $chatId): array
    {
        return $this->db->fetchAll(
            'SELECT ap.*, u.first_name, u.username FROM `ai_permissions` ap
             LEFT JOIN `users` u ON u.telegram_id = ap.user_id
             WHERE ap.chat_id = :cid ORDER BY ap.created_at DESC',
            [':cid' => $chatId]
        );
    }

    // ---- Logs & Escalations ----

    public function logModerationDecision(
        int $chatId,
        string $triggerType,
        string $provider,
        ?string $modelId,
        ?int $actorUserId,
        ?int $targetUserId,
        ?int $messageId,
        ?string $requestedAction,
        ?string $executedAction,
        ?float $confidence,
        ?string $category,
        string $decision,
        ?string $reason,
        int $latencyMs
    ): void {
        $this->db->execute(
            'INSERT INTO `ai_moderation_logs`
                (`chat_id`, `trigger_type`, `provider_slug`, `model_id`, `actor_user_id`, `target_user_id`, `message_id`,
                 `requested_action`, `executed_action`, `confidence`, `category`, `decision`, `reason`, `latency_ms`)
             VALUES (:cid, :trig, :prov, :model, :actor, :target, :mid, :req, :exec, :conf, :cat, :dec, :reason, :ms)',
            [
                ':cid' => $chatId,
                ':trig' => $triggerType,
                ':prov' => substr($provider, 0, 32),
                ':model' => $modelId !== null ? substr($modelId, 0, 120) : null,
                ':actor' => $actorUserId,
                ':target' => $targetUserId,
                ':mid' => $messageId,
                ':req' => $requestedAction !== null ? substr($requestedAction, 0, 64) : null,
                ':exec' => $executedAction !== null ? substr($executedAction, 0, 64) : null,
                ':conf' => $confidence,
                ':cat' => $category !== null ? substr($category, 0, 64) : null,
                ':dec' => $decision,
                ':reason' => $reason !== null ? mb_substr($reason, 0, 500, 'UTF-8') : null,
                ':ms' => max(0, $latencyMs),
            ]
        );
    }

    public function createEscalation(int $chatId, int $targetUserId, int $messageId, string $suggestedAction, string $category, float $confidence, string $excerpt): int
    {
        $this->db->execute(
            'INSERT INTO `ai_escalations` (`chat_id`, `target_user_id`, `message_id`, `suggested_action`, `category`, `confidence`, `excerpt`, `status`)
             VALUES (:cid, :target, :mid, :act, :cat, :conf, :excerpt, "pending")',
            [
                ':cid' => $chatId,
                ':target' => $targetUserId,
                ':mid' => $messageId,
                ':act' => substr($suggestedAction, 0, 32),
                ':cat' => substr($category, 0, 64),
                ':conf' => $confidence,
                ':excerpt' => mb_substr($excerpt, 0, 490, 'UTF-8'),
            ]
        );
        return $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function getEscalation(int $id, int $chatId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `ai_escalations` WHERE `id` = :id AND `chat_id` = :cid', [':id' => $id, ':cid' => $chatId]);
    }

    public function resolveEscalation(int $id, int $chatId, string $status, int $resolvedBy): void
    {
        $this->db->execute(
            'UPDATE `ai_escalations` SET `status` = :st, `resolved_by` = :by, `resolved_at` = UTC_TIMESTAMP() WHERE `id` = :id AND `chat_id` = :cid',
            [':st' => $status, ':by' => $resolvedBy, ':id' => $id, ':cid' => $chatId]
        );
    }
}
