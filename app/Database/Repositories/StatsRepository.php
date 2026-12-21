<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;

final class StatsRepository
{
    public function __construct(private readonly Connection $db) {}

    /** @return array<string, int> */
    public function globalStats(): array
    {
        return [
            'groups' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `groups` WHERE `is_active` = 1') ?? 0),
            'users' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `users` WHERE `is_bot` = 0') ?? 0),
            'active_users' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `users` WHERE `is_bot` = 0 AND `last_seen_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)') ?? 0),
            'blocked_users' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `users` WHERE `is_bot_banned` = 1') ?? 0),
            'channels' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `mandatory_subscriptions` WHERE `source_type` = "channel" AND `is_active` = 1') ?? 0),
            'broadcasts' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `broadcast_jobs`') ?? 0),
            'auto_replies' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `auto_replies` WHERE `is_enabled` = 1') ?? 0),
            'messages_processed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs`') ?? 0),
            'messages_deleted' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs` WHERE `action_taken` = "deleted"') ?? 0),
            'warnings' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `user_warnings`') ?? 0),
            'mutes' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `user_mutes`') ?? 0),
            'bans' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `user_bans`') ?? 0),
            'ai_decisions' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `ai_moderation_logs`') ?? 0),
            'ai_executed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `ai_moderation_logs` WHERE `decision` = "executed"') ?? 0),
            'captcha_passed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `captcha_challenges` WHERE `status` = "passed"') ?? 0),
            'captcha_failed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `captcha_challenges` WHERE `status` IN ("failed","expired")') ?? 0),
            'spam_events' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs` WHERE `module` = "antispam"') ?? 0),
            'flood_events' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs` WHERE `module` = "antiflood"') ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function listRecentAuditLogs(int $limit = 12): array
    {
        return $this->db->fetchAll("SELECT * FROM `audit_logs` ORDER BY `id` DESC LIMIT {$limit}");
    }

    /** @return array<string, int> */
    public function groupStats(int $chatId): array
    {
        return [
            'messages_processed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs` WHERE `chat_id` = :c', [':c' => $chatId]) ?? 0),
            'messages_deleted' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs` WHERE `chat_id` = :c AND `action_taken` = "deleted"', [':c' => $chatId]) ?? 0),
            'warnings' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `user_warnings` WHERE `chat_id` = :c', [':c' => $chatId]) ?? 0),
            'mutes' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `user_mutes` WHERE `chat_id` = :c', [':c' => $chatId]) ?? 0),
            'bans' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `user_bans` WHERE `chat_id` = :c', [':c' => $chatId]) ?? 0),
            'ai_decisions' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `ai_moderation_logs` WHERE `chat_id` = :c', [':c' => $chatId]) ?? 0),
            'ai_executed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `ai_moderation_logs` WHERE `chat_id` = :c AND `decision` = "executed"', [':c' => $chatId]) ?? 0),
            'captcha_passed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `captcha_challenges` WHERE `chat_id` = :c AND `status` = "passed"', [':c' => $chatId]) ?? 0),
            'captcha_failed' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `captcha_challenges` WHERE `chat_id` = :c AND `status` IN ("failed","expired")', [':c' => $chatId]) ?? 0),
            'spam_events' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs` WHERE `chat_id` = :c AND `module` = "antispam"', [':c' => $chatId]) ?? 0),
            'flood_events' => (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `message_logs` WHERE `chat_id` = :c AND `module` = "antiflood"', [':c' => $chatId]) ?? 0),
        ];
    }
}
