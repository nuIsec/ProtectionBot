<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;
use App\Security\InputSanitizer;

/**
 * Per-group settings repository for controlled Social AI Interaction.
 */
final class SocialAiRepository
{
    public const ALLOWED_COLUMNS = [
        'is_enabled', 'auto_greetings', 'reply_greetings', 'reply_questions',
        'frequency_pct', 'cooldown_user_sec', 'cooldown_group_sec', 'max_per_hour',
        'allowed_langs_json', 'exempt_users_json', 'quiet_mode', 'personality',
    ];

    public function __construct(private readonly Connection $db) {}

    /** @return array<string, mixed> */
    public function getSettings(int $chatId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM `social_ai_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]);
        if ($row !== null) {
            return $row;
        }
        $this->db->execute('INSERT IGNORE INTO `social_ai_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
        return $this->db->fetchOne('SELECT * FROM `social_ai_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]) ?? [
            'chat_id' => $chatId,
            'is_enabled' => 0,
            'auto_greetings' => 1,
            'reply_greetings' => 1,
            'reply_questions' => 0,
            'frequency_pct' => 60,
            'cooldown_user_sec' => 30,
            'cooldown_group_sec' => 10,
            'max_per_hour' => 20,
            'allowed_langs_json' => null,
            'exempt_users_json' => null,
            'quiet_mode' => 0,
            'personality' => null,
        ];
    }

    public function updateField(int $chatId, string $column, mixed $value): bool
    {
        if (!in_array($column, self::ALLOWED_COLUMNS, true)) {
            return false;
        }
        if ($column === 'personality' && is_string($value)) {
            $value = InputSanitizer::cleanText($value, 480);
        }
        $this->db->execute('INSERT IGNORE INTO `social_ai_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
        $this->db->execute(
            "UPDATE `social_ai_settings` SET `{$column}` = :val WHERE `chat_id` = :cid",
            [':val' => $value, ':cid' => $chatId]
        );
        return true;
    }

    public function toggleField(int $chatId, string $column): ?bool
    {
        if (!in_array($column, ['is_enabled', 'auto_greetings', 'reply_greetings', 'reply_questions', 'quiet_mode'], true)) {
            return null;
        }
        $row = $this->getSettings($chatId);
        $next = ((int) ($row[$column] ?? 0)) === 1 ? 0 : 1;
        $this->updateField($chatId, $column, $next);
        return $next === 1;
    }

    /** @return list<int> */
    public function getExemptUsers(array $settings): array
    {
        $raw = $settings['exempt_users_json'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', $decoded), static fn(int $id): bool => $id > 0)));
    }

    public function toggleExemptUser(int $chatId, int $userId): bool
    {
        $settings = $this->getSettings($chatId);
        $list = $this->getExemptUsers($settings);
        if (in_array($userId, $list, true)) {
            $list = array_values(array_filter($list, static fn(int $id): bool => $id !== $userId));
            $added = false;
        } else {
            $list[] = $userId;
            $added = true;
        }
        $this->updateField($chatId, 'exempt_users_json', (string) json_encode($list));
        return $added;
    }

    /** @return list<string> */
    public function getAllowedLangs(array $settings): array
    {
        $raw = $settings['allowed_langs_json'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return ['ar', 'en', 'es', 'zh', 'ru'];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || $decoded === []) {
            return ['ar', 'en', 'es', 'zh', 'ru'];
        }
        $valid = array_values(array_intersect(array_map('strval', $decoded), ['ar', 'en', 'es', 'zh', 'ru']));
        return $valid !== [] ? $valid : ['ar', 'en', 'es', 'zh', 'ru'];
    }

    public function toggleAllowedLang(int $chatId, string $lang): void
    {
        if (!in_array($lang, ['ar', 'en', 'es', 'zh', 'ru'], true)) {
            return;
        }
        $settings = $this->getSettings($chatId);
        $langs = $this->getAllowedLangs($settings);
        if (in_array($lang, $langs, true)) {
            if (count($langs) > 1) {
                $langs = array_values(array_filter($langs, static fn(string $c): bool => $c !== $lang));
            }
        } else {
            $langs[] = $lang;
        }
        $this->updateField($chatId, 'allowed_langs_json', (string) json_encode($langs));
    }

    /**
     * Checks per-user cooldown, per-group cooldown, and hourly response cap using flood_tracker.
     */
    public function canRespondNow(int $chatId, int $userId, int $userCooldownSec, int $groupCooldownSec, int $maxPerHour): bool
    {
        if ($userCooldownSec > 0) {
            $cnt = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'social_user'
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$userCooldownSec} SECOND)",
                [':cid' => $chatId, ':uid' => $userId]
            ) ?? 0);
            if ($cnt > 0) {
                return false;
            }
        }

        if ($groupCooldownSec > 0) {
            $cnt = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `event_type` = 'social_group'
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$groupCooldownSec} SECOND)",
                [':cid' => $chatId]
            ) ?? 0);
            if ($cnt > 0) {
                return false;
            }
        }

        if ($maxPerHour > 0) {
            $cnt = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `event_type` = 'social_group'
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3600 SECOND)",
                [':cid' => $chatId]
            ) ?? 0);
            if ($cnt >= $maxPerHour) {
                return false;
            }
        }

        return true;
    }

    public function recordResponse(int $chatId, int $userId): void
    {
        $this->db->execute(
            "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`, `created_at`)
             VALUES (:cid, :uid, 'social_user', NULL, UTC_TIMESTAMP()),
                    (:cid2, 0, 'social_group', NULL, UTC_TIMESTAMP())",
            [':cid' => $chatId, ':uid' => $userId, ':cid2' => $chatId]
        );
    }
}
