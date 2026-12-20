<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Connection;

/**
 * Generates and consumes single-use, owner-bound callback confirmation tokens
 * to prevent callback replay, spoofing, and Telegram 64-byte payload overflows.
 */
final class CallbackGuard
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string, mixed> $payload
     */
    public function createToken(int $ownerUserId, string $actionType, ?int $chatId, array $payload, int $ttlSeconds = 600): string
    {
        $token = bin2hex(random_bytes(8)); // 16 hex chars, safe for 64-byte callback_data
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(30, $ttlSeconds));

        $this->db->execute(
            'INSERT INTO `callback_tokens` (`token`, `owner_user_id`, `action_type`, `chat_id`, `payload_json`, `used`, `expires_at`)
             VALUES (:tok, :owner, :type, :cid, :payload, 0, :exp)',
            [
                ':tok' => $token,
                ':owner' => $ownerUserId,
                ':type' => substr($actionType, 0, 48),
                ':cid' => $chatId,
                ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':exp' => $expiresAt,
            ]
        );

        return $token;
    }

    /**
     * Verifies ownership, expiry, and single-use status, then marks the token as consumed atomically.
     *
     * @return array{action_type: string, chat_id: int|null, payload: array<string, mixed>}|null
     */
    public function consumeToken(string $token, int $requestingUserId): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $token)) {
            return null;
        }

        return $this->db->transaction(function () use ($token, $requestingUserId): ?array {
            $row = $this->db->fetchOne(
                'SELECT * FROM `callback_tokens` WHERE `token` = :tok FOR UPDATE',
                [':tok' => $token]
            );
            if ($row === null) {
                return null;
            }
            if ((int) $row['used'] === 1) {
                return null;
            }
            if ((int) $row['owner_user_id'] !== $requestingUserId) {
                return null;
            }
            if (strtotime((string) $row['expires_at'] . ' UTC') < time()) {
                return null;
            }

            $this->db->execute('UPDATE `callback_tokens` SET `used` = 1 WHERE `id` = :id', [':id' => (int) $row['id']]);
            $payload = json_decode((string) $row['payload_json'], true);

            return [
                'action_type' => (string) $row['action_type'],
                'chat_id' => $row['chat_id'] !== null ? (int) $row['chat_id'] : null,
                'payload' => is_array($payload) ? $payload : [],
            ];
        });
    }

    public function cleanupExpired(): int
    {
        return $this->db->execute(
            'DELETE FROM `callback_tokens` WHERE `expires_at` < :now OR (`used` = 1 AND `created_at` < DATE_SUB(NOW(), INTERVAL 1 DAY))',
            [':now' => gmdate('Y-m-d H:i:s')]
        );
    }
}
