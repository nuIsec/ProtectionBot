<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;

final class ModerationRepository
{
    public function __construct(private readonly Connection $db) {}

    public function recordAction(
        int $chatId,
        int $targetUserId,
        ?int $actorUserId,
        string $source,
        string $actionType,
        ?string $reason,
        ?int $durationSeconds,
        string $issuedAtUtc,
        ?string $expiresAtUtc,
        ?int $messageId = null
    ): int {
        $this->db->execute(
            'INSERT INTO `moderation_actions`
                (`chat_id`, `target_user_id`, `actor_user_id`, `source`, `action_type`, `reason`, `duration_seconds`, `issued_at`, `expires_at`, `message_id`)
             VALUES (:cid, :target, :actor, :src, :type, :reason, :dur, :issued, :exp, :mid)',
            [
                ':cid' => $chatId,
                ':target' => $targetUserId,
                ':actor' => $actorUserId,
                ':src' => $source,
                ':type' => substr($actionType, 0, 48),
                ':reason' => $reason !== null ? mb_substr($reason, 0, 500, 'UTF-8') : null,
                ':dur' => $durationSeconds,
                ':issued' => $issuedAtUtc,
                ':exp' => $expiresAtUtc,
                ':mid' => $messageId,
            ]
        );
        return $this->db->lastInsertId();
    }

    public function addWarning(int $chatId, int $userId, ?int $issuedBy, string $source, ?string $reason, int $expiryHours = 168): int
    {
        $expires = $expiryHours > 0 ? gmdate('Y-m-d H:i:s', time() + ($expiryHours * 3600)) : null;
        $this->db->execute(
            'INSERT INTO `user_warnings` (`chat_id`, `user_id`, `issued_by`, `source`, `reason`, `is_active`, `expires_at`)
             VALUES (:cid, :uid, :by, :src, :reason, 1, :exp)',
            [
                ':cid' => $chatId,
                ':uid' => $userId,
                ':by' => $issuedBy,
                ':src' => substr($source, 0, 32),
                ':reason' => $reason !== null ? mb_substr($reason, 0, 500, 'UTF-8') : null,
                ':exp' => $expires,
            ]
        );
        return $this->countActiveWarnings($chatId, $userId);
    }

    public function countActiveWarnings(int $chatId, int $userId): int
    {
        return (int) ($this->db->fetchColumn(
            'SELECT COUNT(*) FROM `user_warnings`
             WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1
               AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())',
            [':cid' => $chatId, ':uid' => $userId]
        ) ?? 0);
    }

    public function removeLatestWarning(int $chatId, int $userId): bool
    {
        $row = $this->db->fetchOne(
            'SELECT `id` FROM `user_warnings` WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1 ORDER BY `id` DESC LIMIT 1',
            [':cid' => $chatId, ':uid' => $userId]
        );
        if ($row === null) {
            return false;
        }
        $this->db->execute('UPDATE `user_warnings` SET `is_active` = 0 WHERE `id` = :id', [':id' => (int) $row['id']]);
        return true;
    }

    public function resetWarnings(int $chatId, int $userId): void
    {
        $this->db->execute(
            'UPDATE `user_warnings` SET `is_active` = 0 WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1',
            [':cid' => $chatId, ':uid' => $userId]
        );
    }

    public function recordMute(int $chatId, int $userId, ?int $mutedBy, string $scope, ?string $reason, string $issuedAtUtc, ?string $expiresAtUtc): int
    {
        $this->db->execute(
            'UPDATE `user_mutes` SET `is_active` = 0, `unmuted_at` = UTC_TIMESTAMP() WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1',
            [':cid' => $chatId, ':uid' => $userId]
        );
        $this->db->execute(
            'INSERT INTO `user_mutes` (`chat_id`, `user_id`, `muted_by`, `restriction_scope`, `reason`, `issued_at`, `expires_at`, `is_active`)
             VALUES (:cid, :uid, :by, :scope, :reason, :issued, :exp, 1)',
            [
                ':cid' => $chatId,
                ':uid' => $userId,
                ':by' => $mutedBy,
                ':scope' => substr($scope, 0, 64),
                ':reason' => $reason !== null ? mb_substr($reason, 0, 500, 'UTF-8') : null,
                ':issued' => $issuedAtUtc,
                ':exp' => $expiresAtUtc,
            ]
        );
        return $this->db->lastInsertId();
    }

    public function deactivateMute(int $chatId, int $userId): void
    {
        $this->db->execute(
            'UPDATE `user_mutes` SET `is_active` = 0, `unmuted_at` = UTC_TIMESTAMP() WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1',
            [':cid' => $chatId, ':uid' => $userId]
        );
    }

    public function recordBan(int $chatId, int $userId, ?int $bannedBy, ?string $reason, string $issuedAtUtc, ?string $expiresAtUtc): int
    {
        $this->db->execute(
            'UPDATE `user_bans` SET `is_active` = 0, `unbanned_at` = UTC_TIMESTAMP() WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1',
            [':cid' => $chatId, ':uid' => $userId]
        );
        $this->db->execute(
            'INSERT INTO `user_bans` (`chat_id`, `user_id`, `banned_by`, `reason`, `issued_at`, `expires_at`, `is_active`)
             VALUES (:cid, :uid, :by, :reason, :issued, :exp, 1)',
            [
                ':cid' => $chatId,
                ':uid' => $userId,
                ':by' => $bannedBy,
                ':reason' => $reason !== null ? mb_substr($reason, 0, 500, 'UTF-8') : null,
                ':issued' => $issuedAtUtc,
                ':exp' => $expiresAtUtc,
            ]
        );
        return $this->db->lastInsertId();
    }

    public function deactivateBan(int $chatId, int $userId): void
    {
        $this->db->execute(
            'UPDATE `user_bans` SET `is_active` = 0, `unbanned_at` = UTC_TIMESTAMP() WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1',
            [':cid' => $chatId, ':uid' => $userId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function getActiveMutes(int $chatId, int $limit = 15): array
    {
        return $this->db->fetchAll(
            "SELECT m.*, u.first_name, u.username FROM `user_mutes` m
             LEFT JOIN `users` u ON u.telegram_id = m.user_id
             WHERE m.chat_id = :cid AND m.is_active = 1
             ORDER BY m.issued_at DESC LIMIT {$limit}",
            [':cid' => $chatId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function getActiveBans(int $chatId, int $limit = 15): array
    {
        return $this->db->fetchAll(
            "SELECT b.*, u.first_name, u.username FROM `user_bans` b
             LEFT JOIN `users` u ON u.telegram_id = b.user_id
             WHERE b.chat_id = :cid AND b.is_active = 1
             ORDER BY b.issued_at DESC LIMIT {$limit}",
            [':cid' => $chatId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function getUserHistory(int $chatId, int $userId, int $limit = 10): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `moderation_actions` WHERE `chat_id` = :cid AND `target_user_id` = :uid ORDER BY `id` DESC LIMIT {$limit}",
            [':cid' => $chatId, ':uid' => $userId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function getUserWarnings(int $chatId, int $userId, int $limit = 10): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `user_warnings` WHERE `chat_id` = :cid AND `user_id` = :uid AND `is_active` = 1 ORDER BY `id` DESC LIMIT {$limit}",
            [':cid' => $chatId, ':uid' => $userId]
        );
    }

    public function scheduleTask(string $taskType, ?int $chatId, ?int $userId, array $payload, string $runAtUtc): int
    {
        $this->db->execute(
            'INSERT INTO `scheduled_tasks` (`task_type`, `chat_id`, `user_id`, `payload_json`, `run_at`, `status`)
             VALUES (:type, :cid, :uid, :payload, :run, "pending")',
            [
                ':type' => substr($taskType, 0, 48),
                ':cid' => $chatId,
                ':uid' => $userId,
                ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                ':run' => $runAtUtc,
            ]
        );
        return $this->db->lastInsertId();
    }

    public function cancelPendingTasks(string $taskType, int $chatId, int $userId): void
    {
        $this->db->execute(
            'UPDATE `scheduled_tasks` SET `status` = "cancelled" WHERE `task_type` = :type AND `chat_id` = :cid AND `user_id` = :uid AND `status` = "pending"',
            [':type' => $taskType, ':cid' => $chatId, ':uid' => $userId]
        );
    }
}
