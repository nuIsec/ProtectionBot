<?php

declare(strict_types=1);

namespace App\Protection\MediaProtection;

use App\Database\Connection;
use App\Database\Repositories\GroupRepository;
use App\Moderation\ModerationService;

/**
 * Independent Media Protection for 11 media categories:
 * photo, video, gif/animation, sticker, document, audio, voice, video_note, contact, location, poll.
 * Also supports blocking media specifically from new members.
 */
final class MediaProtection
{
    private const MEDIA_FIELDS = [
        'photo' => 'media_block_photo',
        'video' => 'media_block_video',
        'animation' => 'media_block_gif',
        'sticker' => 'media_block_sticker',
        'document' => 'media_block_document',
        'audio' => 'media_block_audio',
        'voice' => 'media_block_voice',
        'video_note' => 'media_block_video_note',
        'contact' => 'media_block_contact',
        'location' => 'media_block_location',
        'venue' => 'media_block_location',
        'poll' => 'media_block_poll',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationService $moderation
    ) {}

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluate(int $chatId, array $message, array $settings, string $lang): bool
    {
        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        if ($this->groupRepo->isExempt($chatId, $userId, 'media')) {
            return false;
        }

        $detected = $this->detectMediaType($message);
        if ($detected === null) {
            return false;
        }

        $blocked = false;
        $viaPollStandalone = false;
        $mediaEnabled = (int) ($settings['media_enabled'] ?? 0) === 1;
        $column = self::MEDIA_FIELDS[$detected] ?? null;

        if ($mediaEnabled && $column !== null && (int) ($settings[$column] ?? 0) === 1) {
            $blocked = true;
        }

        // Poll protection standalone switch (does NOT trigger media_action mute when media_enabled = 0)
        if (!$blocked && $detected === 'poll' && (int) ($settings['poll_protection_enabled'] ?? 0) === 1) {
            $blocked = true;
            $viaPollStandalone = !$mediaEnabled;
        }

        // "Block media from new members" strictly respects media_enabled === 1
        if (!$blocked && $mediaEnabled && (int) ($settings['media_block_new_members'] ?? 0) === 1) {
            $isNew = $this->isRecentlyJoined($chatId, $userId);
            if ($isNew) {
                $blocked = true;
            }
        }

        if (!$blocked) {
            return false;
        }

        $msgId = (int) ($message['message_id'] ?? 0);
        $userName = trim((string) ($user['first_name'] ?? ''));

        $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, $viaPollStandalone ? 'poll_protection' : 'media');

        if ($viaPollStandalone) {
            return true;
        }

        $action = (string) ($settings['media_action'] ?? 'delete');
        $muteMinutes = max(1, (int) ($settings['media_mute_minutes'] ?? 15));

        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, $userName, null, 'protection', "blocked_media_{$detected}", $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, $userName, null, 'protection', "blocked_media_{$detected}", $muteMinutes * 60, time(), 'all', $lang),
            default => null,
        };

        return true;
    }

    /** @param array<string, mixed> $message */
    public function detectMediaType(array $message): ?string
    {
        foreach (array_keys(self::MEDIA_FIELDS) as $field) {
            if (isset($message[$field])) {
                return $field;
            }
        }
        return null;
    }

    private function isRecentlyJoined(int $chatId, int $userId): bool
    {
        $row = $this->db->fetchOne(
            "SELECT `id` FROM `flood_tracker`
             WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'join'
               AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 MINUTE)
             LIMIT 1",
            [':cid' => $chatId, ':uid' => $userId]
        );
        return $row !== null;
    }
}
