<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;

final class BroadcastRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param list<int>|null $targetIds
     */
    public function createJob(
        int $createdBy,
        string $targetScope,
        string $contentType,
        ?string $textContent,
        ?string $mediaFileId,
        ?int $forwardFromChatId,
        ?int $forwardMessageId,
        ?array $targetIds = null,
        ?string $scheduledAtUtc = null
    ): int {
        $status = $scheduledAtUtc !== null ? 'scheduled' : 'pending';
        $this->db->execute(
            'INSERT INTO `broadcast_jobs`
                (`created_by`, `target_scope`, `target_ids_json`, `content_type`, `text_content`,
                 `media_file_id`, `forward_from_chat_id`, `forward_message_id`, `status`, `scheduled_at`)
             VALUES (:by, :scope, :ids, :ctype, :txt, :fid, :fchat, :fmsg, :st, :sched)',
            [
                ':by' => $createdBy,
                ':scope' => $targetScope,
                ':ids' => $targetIds !== null ? json_encode(array_values(array_unique(array_map('intval', $targetIds)))) : null,
                ':ctype' => $contentType,
                ':txt' => $textContent,
                ':fid' => $mediaFileId,
                ':fchat' => $forwardFromChatId,
                ':fmsg' => $forwardMessageId,
                ':st' => $status,
                ':sched' => $scheduledAtUtc,
            ]
        );
        return $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `broadcast_jobs` WHERE `id` = :id', [':id' => $id]);
    }

    /** @return list<array<string, mixed>> */
    public function listRecent(int $limit = 10): array
    {
        return $this->db->fetchAll("SELECT * FROM `broadcast_jobs` ORDER BY `id` DESC LIMIT {$limit}");
    }

    /** @return list<array<string, mixed>> */
    public function getDueJobs(int $limit = 5): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `broadcast_jobs`
             WHERE `status` IN ('pending','running')
                OR (`status` = 'scheduled' AND `scheduled_at` <= UTC_TIMESTAMP())
             ORDER BY `id` ASC LIMIT {$limit}"
        );
    }

    public function updateProgress(int $id, string $status, int $total, int $sent, int $failed, int $offset): void
    {
        $completed = in_array($status, ['completed', 'cancelled', 'failed'], true) ? ', `completed_at` = UTC_TIMESTAMP()' : '';
        $this->db->execute(
            "UPDATE `broadcast_jobs`
             SET `status` = :st, `total_targets` = :tot, `sent_count` = :sent, `failed_count` = :fail, `last_offset` = :off{$completed}
             WHERE `id` = :id",
            [':st' => $status, ':tot' => $total, ':sent' => $sent, ':fail' => $failed, ':off' => $offset, ':id' => $id]
        );
    }

    public function cancel(int $id): bool
    {
        $affected = $this->db->execute(
            "UPDATE `broadcast_jobs` SET `status` = 'cancelled', `completed_at` = UTC_TIMESTAMP()
             WHERE `id` = :id AND `status` IN ('pending','scheduled','running')",
            [':id' => $id]
        );
        return $affected > 0;
    }

    public function logDelivery(int $jobId, int $targetId, bool $ok, ?string $error = null): void
    {
        $this->db->execute(
            'INSERT INTO `broadcast_logs` (`job_id`, `target_id`, `status`, `error_message`)
             VALUES (:jid, :tid, :st, :err)',
            [
                ':jid' => $jobId,
                ':tid' => $targetId,
                ':st' => $ok ? 'sent' : 'failed',
                ':err' => $error !== null ? mb_substr($error, 0, 250, 'UTF-8') : null,
            ]
        );
    }

    public function countAll(): int
    {
        return (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `broadcast_jobs`') ?? 0);
    }
}
