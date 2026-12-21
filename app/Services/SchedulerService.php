<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Connection;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Logging\Logger;
use App\Moderation\ModerationService;
use App\Security\CallbackGuard;
use App\Security\RateLimiter;
use App\Telegram\BotClient;

/**
 * Cron-compatible task runner for shared PHP hosting (no permanently running daemon required).
 * Handles:
 *  - Temporary mute expiration & permission restoration
 *  - Temporary ban expiration
 *  - CAPTCHA verification expiration & auto-kick/mute
 *  - Anti-raid recovery / emergency lockdown expiration
 *  - Scheduled message deletions
 *  - Expired record pruning (logs, rate limits, flood tracker, tokens, states)
 */
final class SchedulerService
{
    public function __construct(
        private readonly Connection $db,
        private readonly BotClient $bot,
        private readonly ModerationService $moderation,
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly RateLimiter $rateLimiter,
        private readonly CallbackGuard $callbackGuard,
        private readonly ConversationService $conversation,
        private readonly Logger $logger,
        private readonly int $logRetentionDays = 30,
        private readonly int $webhookLogRetentionDays = 7,
        private readonly ?BroadcastService $broadcastService = null
    ) {}

    /**
     * @return array{processed: int, failed: int, cleaned: int}
     */
    public function runDueTasks(int $batchSize = 50): array
    {
        $processed = 0;
        $failed = 0;

        $tasks = $this->db->fetchAll(
            "SELECT * FROM `scheduled_tasks`
             WHERE `status` = 'pending' AND `run_at` <= UTC_TIMESTAMP()
             ORDER BY `run_at` ASC LIMIT {$batchSize}"
        );

        foreach ($tasks as $task) {
            $id = (int) $task['id'];
            // Claim atomically
            $claimed = $this->db->execute(
                "UPDATE `scheduled_tasks` SET `status` = 'running', `attempts` = `attempts` + 1 WHERE `id` = :id AND `status` = 'pending'",
                [':id' => $id]
            );
            if ($claimed === 0) {
                continue;
            }

            try {
                $payload = json_decode((string) ($task['payload_json'] ?? '{}'), true);
                $this->executeTask(
                    (string) $task['task_type'],
                    $task['chat_id'] !== null ? (int) $task['chat_id'] : null,
                    $task['user_id'] !== null ? (int) $task['user_id'] : null,
                    is_array($payload) ? $payload : []
                );
                $this->db->execute(
                    "UPDATE `scheduled_tasks` SET `status` = 'done', `completed_at` = UTC_TIMESTAMP() WHERE `id` = :id",
                    [':id' => $id]
                );
                $processed++;
            } catch (\Throwable $e) {
                $attempts = (int) $task['attempts'] + 1;
                $nextStatus = $attempts >= 3 ? 'failed' : 'pending';
                $this->db->execute(
                    'UPDATE `scheduled_tasks` SET `status` = :st, `last_error` = :err WHERE `id` = :id',
                    [':st' => $nextStatus, ':err' => mb_substr($e->getMessage(), 0, 490, 'UTF-8'), ':id' => $id]
                );
                $this->logger->error('Scheduled task failed', ['task_id' => $id, 'type' => $task['task_type'], 'error' => $e->getMessage()]);
                $failed++;
            }
        }

        if ($this->broadcastService !== null) {
            try {
                $processed += $this->broadcastService->runDueJobs(40);
            } catch (\Throwable $e) {
                $this->logger->error('Scheduled broadcast runner failed', ['error' => $e->getMessage()]);
                $failed++;
            }
        }

        $cleaned = $this->cleanupExpiredRecords();

        return [
            'processed' => $processed,
            'failed' => $failed,
            'cleaned' => $cleaned,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function executeTask(string $type, ?int $chatId, ?int $userId, array $payload): void
    {
        switch ($type) {
            case 'unmute_user':
                if ($chatId !== null && $userId !== null) {
                    $this->moderation->unmute($chatId, $userId, '', null, 'system');
                }
                break;

            case 'unban_user':
                if ($chatId !== null && $userId !== null) {
                    $this->moderation->unban($chatId, $userId, '', null, 'system');
                }
                break;

            case 'delete_message':
                if ($chatId !== null && isset($payload['message_id'])) {
                    $this->bot->deleteMessage($chatId, (int) $payload['message_id']);
                }
                break;

            case 'captcha_expire':
                if ($chatId !== null && $userId !== null) {
                    $challengeId = (int) ($payload['challenge_id'] ?? 0);
                    $row = $this->db->fetchOne(
                        "SELECT * FROM `captcha_challenges` WHERE `id` = :id AND `status` = 'pending'",
                        [':id' => $challengeId]
                    );
                    if ($row === null) {
                        return; // Already passed or failed
                    }
                    $this->db->execute(
                        "UPDATE `captcha_challenges` SET `status` = 'expired', `active_key` = NULL, `resolved_at` = UTC_TIMESTAMP() WHERE `id` = :id AND `status` = 'pending'",
                        [':id' => $challengeId]
                    );
                    if (!empty($row['message_id'])) {
                        $this->bot->deleteMessage($chatId, (int) $row['message_id']);
                    }
                    $cap = $this->settingsRepo->getCaptcha($chatId);
                    $failAction = (string) ($cap['fail_action'] ?? 'kick');
                    if ($failAction === 'mute') {
                        $mins = max(1, (int) ($cap['fail_mute_minutes'] ?? 60));
                        $this->moderation->mute($chatId, $userId, '', null, 'captcha', 'captcha_expired', $mins * 60);
                    } elseif ($failAction === 'ban') {
                        $this->moderation->ban($chatId, $userId, '', null, 'captcha', 'captcha_expired', 0);
                    } else {
                        $this->moderation->kick($chatId, $userId, '', null, 'captcha', 'captcha_expired');
                    }
                }
                break;

            case 'antiraid_recover':
                if ($chatId !== null) {
                    $this->settingsRepo->updateProtectionField($chatId, 'antiraid_active', 0);
                    $this->settingsRepo->updateProtectionField($chatId, 'antiraid_active_until', null);
                    $this->groupRepo->setLockdown($chatId, false, null);
                    $this->logger->audit($chatId, null, 'antiraid_recovered', []);
                }
                break;

            default:
                // Unknown task types are safely ignored
                break;
        }
    }

    public function cleanupExpiredRecords(): int
    {
        $total = 0;
        $total += $this->rateLimiter->cleanupExpired();
        $total += $this->callbackGuard->cleanupExpired();
        $total += $this->conversation->cleanupExpired();
        $total += $this->db->execute('DELETE FROM `flood_tracker` WHERE `created_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $total += $this->db->execute(
            'DELETE FROM `webhook_logs` WHERE `created_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL :d DAY)',
            [':d' => max(1, $this->webhookLogRetentionDays)]
        );
        $total += $this->db->execute(
            'DELETE FROM `message_logs` WHERE `created_at` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL :d DAY)',
            [':d' => max(1, $this->logRetentionDays)]
        );
        $total += $this->db->execute(
            'UPDATE `user_warnings` SET `is_active` = 0 WHERE `is_active` = 1 AND `expires_at` IS NOT NULL AND `expires_at` <= UTC_TIMESTAMP()'
        );
        return $total;
    }
}
