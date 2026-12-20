<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Connection;

/**
 * DB-backed private conversation state machine (for multi-step inputs like adding API keys,
 * banned words, domains, custom rules, welcome messages, log channels, etc.).
 */
final class ConversationService
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string, mixed> $context
     */
    public function set(int $userId, string $stateKey, ?int $chatId = null, array $context = [], int $ttlSeconds = 600): void
    {
        $expires = gmdate('Y-m-d H:i:s', time() + max(60, $ttlSeconds));
        $this->db->execute(
            'INSERT INTO `conversation_states` (`user_id`, `state_key`, `chat_id`, `context_json`, `expires_at`)
             VALUES (:uid, :key, :cid, :ctx, :exp)
             ON DUPLICATE KEY UPDATE
                `state_key` = VALUES(`state_key`),
                `chat_id` = VALUES(`chat_id`),
                `context_json` = VALUES(`context_json`),
                `expires_at` = VALUES(`expires_at`)',
            [
                ':uid' => $userId,
                ':key' => substr($stateKey, 0, 64),
                ':cid' => $chatId,
                ':ctx' => json_encode($context, JSON_UNESCAPED_UNICODE),
                ':exp' => $expires,
            ]
        );
    }

    /**
     * @return array{state_key: string, chat_id: int|null, context: array<string, mixed>}|null
     */
    public function get(int $userId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT `state_key`, `chat_id`, `context_json`, `expires_at` FROM `conversation_states` WHERE `user_id` = :uid',
            [':uid' => $userId]
        );
        if ($row === null) {
            return null;
        }
        if (strtotime((string) $row['expires_at'] . ' UTC') < time()) {
            $this->clear($userId);
            return null;
        }
        $ctx = json_decode((string) ($row['context_json'] ?? '{}'), true);
        return [
            'state_key' => (string) $row['state_key'],
            'chat_id' => $row['chat_id'] !== null ? (int) $row['chat_id'] : null,
            'context' => is_array($ctx) ? $ctx : [],
        ];
    }

    public function clear(int $userId): void
    {
        $this->db->execute('DELETE FROM `conversation_states` WHERE `user_id` = :uid', [':uid' => $userId]);
    }

    public function cleanupExpired(): int
    {
        return $this->db->execute('DELETE FROM `conversation_states` WHERE `expires_at` < UTC_TIMESTAMP()');
    }
}
