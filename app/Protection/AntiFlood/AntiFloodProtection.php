<?php

declare(strict_types=1);

namespace App\Protection\AntiFlood;

use App\Database\Connection;
use App\Moderation\ModerationService;

/**
 * Modular Anti-Flood protection:
 *  - Configurable message frequency limits (max messages / time window)
 *  - Repeated character flood detection
 *  - Excessive emoji detection
 *  - Repeated media detection
 *  - Message burst detection
 *  - Automatic deletion & progressive temporary muting
 */
final class AntiFloodProtection
{
    public function __construct(
        private readonly Connection $db,
        private readonly ModerationService $moderation
    ) {}

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluate(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['antiflood_enabled'] ?? 0) !== 1) {
            return false;
        }

        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        $userName = trim((string) ($user['first_name'] ?? ''));
        $msgId = (int) ($message['message_id'] ?? 0);
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');

        $maxMessages = max(2, (int) ($settings['antiflood_max_messages'] ?? 5));
        $windowSec = max(3, (int) ($settings['antiflood_window_seconds'] ?? 10));
        $hasMedia = isset($message['photo']) || isset($message['video']) || isset($message['animation']) || isset($message['sticker']) || isset($message['document']);

        $reason = null;

        // 1. Sliding-window message frequency
        $count = (int) ($this->db->fetchColumn(
            "SELECT COUNT(*) FROM `flood_tracker`
             WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'message'
               AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$windowSec} SECOND)",
            [':cid' => $chatId, ':uid' => $userId]
        ) ?? 0);

        $this->db->execute(
            "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`) VALUES (:cid, :uid, 'message', NULL)",
            [':cid' => $chatId, ':uid' => $userId]
        );

        if ($count + 1 > $maxMessages) {
            $reason = 'message_flood';
        }

        // 2. Burst detection (3+ messages in 2 seconds)
        if ($reason === null && (int) ($settings['antiflood_burst_detection'] ?? 1) === 1) {
            $burst = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'message'
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 SECOND)",
                [':cid' => $chatId, ':uid' => $userId]
            ) ?? 0);
            if ($burst >= 4) {
                $reason = 'burst_flood';
            }
        }

        // 3. Repeated media detection
        if ($reason === null && $hasMedia && (int) ($settings['antiflood_repeated_media'] ?? 1) === 1) {
            $mediaCount = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'media'
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 SECOND)",
                [':cid' => $chatId, ':uid' => $userId]
            ) ?? 0);
            $this->db->execute(
                "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`) VALUES (:cid, :uid, 'media', NULL)",
                [':cid' => $chatId, ':uid' => $userId]
            );
            if ($mediaCount + 1 >= 4) {
                $reason = 'repeated_media_flood';
            }
        }

        // 4. Repeated character flood (e.g. aaaaaaaaaaaaaaa)
        if ($reason === null && $text !== '' && (int) ($settings['antiflood_repeated_chars'] ?? 1) === 1) {
            $maxRep = max(5, (int) ($settings['antiflood_max_repeated_chars'] ?? 12));
            if (preg_match('/(.)\1{' . ($maxRep - 1) . ',}/u', $text)) {
                $reason = 'repeated_chars_flood';
            }
        }

        // 5. Excessive emojis
        if ($reason === null && $text !== '' && (int) ($settings['antiflood_excessive_emoji'] ?? 1) === 1) {
            $maxEmoji = max(5, (int) ($settings['antiflood_max_emojis'] ?? 15));
            $emojiCount = (int) preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text);
            if ($emojiCount > $maxEmoji) {
                $reason = 'excessive_emoji_flood';
            }
        }

        if ($reason === null) {
            return false;
        }

        if ((int) ($settings['antiflood_delete_messages'] ?? 1) === 1) {
            $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'antiflood');
        }

        $action = (string) ($settings['antiflood_action'] ?? 'mute');
        $baseMinutes = max(1, (int) ($settings['antiflood_mute_minutes'] ?? 15));

        if ((int) ($settings['antiflood_progressive'] ?? 1) === 1 && $action === 'mute') {
            $prevMutes = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `moderation_actions`
                 WHERE `chat_id` = :cid AND `target_user_id` = :uid AND `action_type` = 'mute'
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)",
                [':cid' => $chatId, ':uid' => $userId]
            ) ?? 0);
            $baseMinutes = min(1440, $baseMinutes * (int) pow(2, min(4, $prevMutes)));
        }

        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, $userName, null, 'protection', $reason, $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, $userName, null, 'protection', $reason, $baseMinutes * 60, time(), 'all', $lang),
            'kick' => $this->moderation->kick($chatId, $userId, $userName, null, 'protection', $reason),
            'ban' => $this->moderation->ban($chatId, $userId, $userName, null, 'protection', $reason, 0),
            default => null,
        };

        return true;
    }
}
