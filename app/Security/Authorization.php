<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Connection;
use App\Telegram\BotClient;

/**
 * Real Telegram administrator & bot-level RBAC verification.
 * Never trusts usernames or user-supplied claims.
 */
final class Authorization
{
    /** @var array<string, array<string, mixed>> */
    private array $memberCache = [];

    /**
     * @param list<int> $superAdminIds
     */
    public function __construct(
        private readonly Connection $db,
        private readonly BotClient $bot,
        private readonly array $superAdminIds
    ) {}

    public function isSuperAdmin(int $userId): bool
    {
        if (in_array($userId, $this->superAdminIds, true)) {
            return true;
        }
        $val = $this->db->fetchColumn(
            'SELECT `is_global_admin` FROM `users` WHERE `telegram_id` = :uid',
            [':uid' => $userId]
        );
        return (int) ($val ?? 0) === 1;
    }

    /**
     * Queries real Telegram getChatMember (with per-request cache).
     *
     * @return array<string, mixed>|null
     */
    public function getRealMember(int $chatId, int $userId): ?array
    {
        $cacheKey = "{$chatId}:{$userId}";
        if (isset($this->memberCache[$cacheKey])) {
            return $this->memberCache[$cacheKey];
        }
        $res = $this->bot->getChatMember($chatId, $userId);
        if (($res['ok'] ?? false) === true && isset($res['result']) && is_array($res['result'])) {
            $this->memberCache[$cacheKey] = $res['result'];
            return $res['result'];
        }
        return null;
    }

    public function isTelegramAdmin(int $chatId, int $userId): bool
    {
        $member = $this->getRealMember($chatId, $userId);
        if ($member === null) {
            return false;
        }
        $status = (string) ($member['status'] ?? '');
        return in_array($status, ['creator', 'administrator'], true);
    }

    public function isGroupOwner(int $chatId, int $userId): bool
    {
        $member = $this->getRealMember($chatId, $userId);
        if ($member !== null) {
            return ($member['status'] ?? '') === 'creator';
        }
        return false;
    }

    public function canManageGroup(int $chatId, int $userId): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return true;
        }
        if ($this->isTelegramAdmin($chatId, $userId)) {
            return true;
        }
        $mod = $this->db->fetchColumn(
            'SELECT `can_configure` FROM `group_moderators` WHERE `chat_id` = :cid AND `user_id` = :uid',
            [':cid' => $chatId, ':uid' => $userId]
        );
        return (int) ($mod ?? 0) === 1;
    }

    public function hasModPermission(int $chatId, int $userId, string $action): bool
    {
        if ($this->isSuperAdmin($userId)) {
            return true;
        }
        $member = $this->getRealMember($chatId, $userId);
        if ($member !== null) {
            $status = (string) ($member['status'] ?? '');
            if ($status === 'creator') {
                return true;
            }
            if ($status === 'administrator') {
                return match ($action) {
                    'delete' => !empty($member['can_delete_messages']),
                    'mute', 'unmute', 'ban', 'unban', 'kick', 'restrict_media', 'restrict_links', 'warn', 'unwarn' => !empty($member['can_restrict_members']),
                    default => false,
                };
            }
        }

        $colMap = [
            'warn' => 'can_warn',
            'unwarn' => 'can_warn',
            'mute' => 'can_mute',
            'unmute' => 'can_mute',
            'restrict_media' => 'can_mute',
            'restrict_links' => 'can_mute',
            'ban' => 'can_ban',
            'unban' => 'can_ban',
            'kick' => 'can_kick',
            'delete' => 'can_delete',
        ];
        $col = $colMap[$action] ?? null;
        if ($col === null) {
            return false;
        }
        $val = $this->db->fetchColumn(
            "SELECT `{$col}` FROM `group_moderators` WHERE `chat_id` = :cid AND `user_id` = :uid",
            [':cid' => $chatId, ':uid' => $userId]
        );
        return (int) ($val ?? 0) === 1;
    }

    public function canBotPerform(int $chatId, int $botUserId, string $action): bool
    {
        $member = $this->getRealMember($chatId, $botUserId);
        if ($member === null) {
            return false;
        }
        $status = (string) ($member['status'] ?? '');
        if ($status === 'creator') {
            return true;
        }
        if ($status !== 'administrator') {
            return false;
        }
        return match ($action) {
            'delete' => !empty($member['can_delete_messages']),
            'mute', 'unmute', 'ban', 'unban', 'kick', 'restrict_media', 'restrict_links', 'captcha' => !empty($member['can_restrict_members']),
            'warn', 'unwarn' => true,
            default => false,
        };
    }
}
