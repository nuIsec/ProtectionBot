<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Connection;
use App\Database\Repositories\BroadcastRepository;
use App\Telegram\BotClient;

/**
 * Executes text, photo, video, document, and forwarded broadcasts in safe resumable batches.
 */
final class BroadcastService
{
    public function __construct(
        private readonly Connection $db,
        private readonly BotClient $bot,
        private readonly BroadcastRepository $repo
    ) {}

    /**
     * Resolves target Telegram chat IDs for a broadcast job.
     *
     * @param array<string, mixed> $job
     * @return list<int>
     */
    public function resolveTargets(array $job): array
    {
        $scope = (string) ($job['target_scope'] ?? 'all_users');
        if ($scope === 'selected_users') {
            $decoded = json_decode((string) ($job['target_ids_json'] ?? '[]'), true);
            if (!is_array($decoded)) {
                return [];
            }
            return array_values(array_unique(array_filter(array_map('intval', $decoded), static fn(int $id): bool => $id !== 0)));
        }

        $ids = [];
        if ($scope === 'all_users' || $scope === 'all') {
            $rows = $this->db->fetchAll('SELECT `telegram_id` FROM `users` WHERE `is_bot` = 0 AND `is_bot_banned` = 0 ORDER BY `id` ASC');
            foreach ($rows as $r) {
                $ids[] = (int) $r['telegram_id'];
            }
        }
        if ($scope === 'groups' || $scope === 'all') {
            $rows = $this->db->fetchAll('SELECT `chat_id` FROM `groups` WHERE `is_active` = 1 ORDER BY `id` ASC');
            foreach ($rows as $r) {
                $ids[] = (int) $r['chat_id'];
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Processes one batch of a broadcast job (cron & immediate safe).
     *
     * @return array{status: string, sent: int, failed: int, total: int}
     */
    public function processJob(int $jobId, int $batchSize = 40): array
    {
        $job = $this->repo->find($jobId);
        if ($job === null) {
            return ['status' => 'failed', 'sent' => 0, 'failed' => 0, 'total' => 0];
        }
        if ((string) $job['status'] === 'cancelled') {
            return ['status' => 'cancelled', 'sent' => (int) $job['sent_count'], 'failed' => (int) $job['failed_count'], 'total' => (int) $job['total_targets']];
        }

        $targets = $this->resolveTargets($job);
        $total = count($targets);
        $offset = (int) $job['last_offset'];
        $sent = (int) $job['sent_count'];
        $failed = (int) $job['failed_count'];

        if ($total === 0) {
            $this->repo->updateProgress($jobId, 'completed', 0, $sent, $failed, 0);
            return ['status' => 'completed', 'sent' => 0, 'failed' => 0, 'total' => 0];
        }

        $this->repo->updateProgress($jobId, 'running', $total, $sent, $failed, $offset);
        $slice = array_slice($targets, $offset, $batchSize);

        foreach ($slice as $targetId) {
            // Re-check cancellation mid-run
            $fresh = $this->repo->find($jobId);
            if ($fresh === null || (string) $fresh['status'] === 'cancelled') {
                return ['status' => 'cancelled', 'sent' => $sent, 'failed' => $failed, 'total' => $total];
            }

            $res = $this->sendToTarget($targetId, $job);
            $ok = ($res['ok'] ?? false) === true;
            if ($ok) {
                $sent++;
            } else {
                $failed++;
            }
            $this->repo->logDelivery($jobId, $targetId, $ok, $ok ? null : (string) ($res['description'] ?? 'send_failed'));
            $offset++;
        }

        $finalStatus = $offset >= $total ? 'completed' : 'running';
        $this->repo->updateProgress($jobId, $finalStatus, $total, $sent, $failed, $offset);

        return ['status' => $finalStatus, 'sent' => $sent, 'failed' => $failed, 'total' => $total];
    }

    public function runDueJobs(int $batchPerJob = 40): int
    {
        $jobs = $this->repo->getDueJobs(5);
        $count = 0;
        foreach ($jobs as $job) {
            $this->processJob((int) $job['id'], $batchPerJob);
            $count++;
        }
        return $count;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function sendToTarget(int $targetId, array $job): array
    {
        $type = (string) ($job['content_type'] ?? 'text');
        $text = (string) ($job['text_content'] ?? '');
        $fileId = (string) ($job['media_file_id'] ?? '');

        return match ($type) {
            'photo' => $this->bot->sendPhoto($targetId, $fileId, $text),
            'video' => $this->bot->call('sendVideo', ['chat_id' => $targetId, 'video' => $fileId, 'caption' => $text, 'parse_mode' => 'HTML']),
            'document' => $this->bot->call('sendDocument', ['chat_id' => $targetId, 'document' => $fileId, 'caption' => $text, 'parse_mode' => 'HTML']),
            'forward' => $this->bot->call('forwardMessage', [
                'chat_id' => $targetId,
                'from_chat_id' => (int) ($job['forward_from_chat_id'] ?? 0),
                'message_id' => (int) ($job['forward_message_id'] ?? 0),
            ]),
            default => $this->bot->sendMessage($targetId, $text),
        };
    }
}
