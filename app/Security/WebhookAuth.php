<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Connection;

/**
 * Verifies Telegram's X-Telegram-Bot-Api-Secret-Token header in constant time
 * and guarantees webhook update_id idempotency via unique DB constraints.
 */
final class WebhookAuth
{
    public function __construct(
        private readonly string $expectedSecret,
        private readonly Connection $db
    ) {}

    public function verifySecretHeader(?string $receivedSecret): bool
    {
        if ($this->expectedSecret === '' || $receivedSecret === null || $receivedSecret === '') {
            return false;
        }
        return hash_equals($this->expectedSecret, $receivedSecret);
    }

    /**
     * Attempts to claim an update_id atomically.
     * Returns true if this is a fresh update; false if already processed (duplicate).
     */
    public function claimUpdate(int $updateId, string $updateType, ?int $chatId, ?int $userId): bool
    {
        try {
            $this->db->execute(
                'INSERT INTO `webhook_logs` (`update_id`, `update_type`, `chat_id`, `user_id`, `status`) VALUES (:uid, :type, :cid, :actor, :status)',
                [
                    ':uid' => $updateId,
                    ':type' => substr($updateType, 0, 48),
                    ':cid' => $chatId,
                    ':actor' => $userId,
                    ':status' => 'processing',
                ]
            );
            return true;
        } catch (\PDOException $e) {
            // SQLSTATE 23000 = Integrity constraint violation (duplicate update_id)
            if ($e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }

    public function markUpdateDone(int $updateId, int $durationMs, ?string $error = null): void
    {
        $status = $error === null ? 'processed' : 'failed';
        $safeError = $error !== null ? mb_substr(InputSanitizer::redactSecrets($error), 0, 490, 'UTF-8') : null;
        $this->db->execute(
            'UPDATE `webhook_logs` SET `status` = :status, `duration_ms` = :ms, `error_message` = :err WHERE `update_id` = :uid',
            [
                ':status' => $status,
                ':ms' => max(0, $durationMs),
                ':err' => $safeError,
                ':uid' => $updateId,
            ]
        );
    }
}
