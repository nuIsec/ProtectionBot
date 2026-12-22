<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;

final class GroupRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly string $defaultLang = 'ar'
    ) {}

    /**
     * Ensures a group and all of its independent setting rows exist atomically.
     *
     * @param array<string, mixed> $chat
     */
    public function ensureGroup(array $chat): void
    {
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId >= 0) {
            return; // Only groups/supergroups have negative chat IDs
        }

        $title = substr((string) ($chat['title'] ?? ''), 0, 255);
        $username = isset($chat['username']) ? substr((string) $chat['username'], 0, 64) : null;
        $type = ($chat['type'] ?? 'supergroup') === 'group' ? 'group' : 'supergroup';

        $this->db->transaction(function () use ($chatId, $title, $username, $type): void {
            $this->db->execute(
                'INSERT INTO `groups` (`chat_id`, `title`, `username`, `type`, `language_code`, `is_active`)
                 VALUES (:cid, :title, :uname, :type, :lang, 1)
                 ON DUPLICATE KEY UPDATE
                    `title` = VALUES(`title`),
                    `username` = VALUES(`username`),
                    `type` = VALUES(`type`),
                    `is_active` = 1',
                [
                    ':cid' => $chatId,
                    ':title' => $title,
                    ':uname' => $username,
                    ':type' => $type,
                    ':lang' => $this->defaultLang,
                ]
            );

            $this->db->execute('INSERT IGNORE INTO `group_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
            $this->db->execute('INSERT IGNORE INTO `protection_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
            $this->db->execute('INSERT IGNORE INTO `captcha_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
            $this->db->execute('INSERT IGNORE INTO `ai_settings` (`chat_id`, `response_language`) VALUES (:cid, :lang)', [':cid' => $chatId, ':lang' => $this->defaultLang]);
            $this->db->execute('INSERT IGNORE INTO `welcome_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
            $this->db->execute('INSERT IGNORE INTO `goodbye_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
            $this->db->execute('INSERT IGNORE INTO `social_ai_settings` (`chat_id`) VALUES (:cid)', [':cid' => $chatId]);
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $chatId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `groups` WHERE `chat_id` = :cid', [':cid' => $chatId]);
    }

    public function getLanguage(int $chatId): string
    {
        $val = $this->db->fetchColumn('SELECT `language_code` FROM `groups` WHERE `chat_id` = :cid', [':cid' => $chatId]);
        return is_string($val) && $val !== '' ? $val : $this->defaultLang;
    }

    public function setLanguage(int $chatId, string $lang): void
    {
        $this->db->execute('UPDATE `groups` SET `language_code` = :lang WHERE `chat_id` = :cid', [':lang' => $lang, ':cid' => $chatId]);
    }

    public function setInactive(int $chatId): void
    {
        $this->db->execute('UPDATE `groups` SET `is_active` = 0, `bot_is_admin` = 0 WHERE `chat_id` = :cid', [':cid' => $chatId]);
    }

    /**
     * @param array<string, bool|int> $perms
     */
    public function updateBotPermissions(int $chatId, array $perms): void
    {
        $this->db->execute(
            'UPDATE `groups` SET
                `bot_is_admin` = :admin,
                `bot_can_delete` = :del,
                `bot_can_restrict` = :res,
                `bot_can_invite` = :inv,
                `bot_can_promote` = :pro,
                `bot_can_pin` = :pin
             WHERE `chat_id` = :cid',
            [
                ':admin' => !empty($perms['is_admin']) ? 1 : 0,
                ':del' => !empty($perms['can_delete_messages']) ? 1 : 0,
                ':res' => !empty($perms['can_restrict_members']) ? 1 : 0,
                ':inv' => !empty($perms['can_invite_users']) ? 1 : 0,
                ':pro' => !empty($perms['can_promote_members']) ? 1 : 0,
                ':pin' => !empty($perms['can_pin_messages']) ? 1 : 0,
                ':cid' => $chatId,
            ]
        );
    }

    public function updateMemberCount(int $chatId, int $count): void
    {
        $this->db->execute('UPDATE `groups` SET `member_count` = :c WHERE `chat_id` = :cid', [':c' => max(0, $count), ':cid' => $chatId]);
    }

    public function setLogChannel(int $chatId, ?int $channelId): void
    {
        $this->db->execute('UPDATE `groups` SET `log_channel_id` = :lid WHERE `chat_id` = :cid', [':lid' => $channelId, ':cid' => $chatId]);
    }

    public function setLockdown(int $chatId, bool $active, ?string $untilUtc = null): void
    {
        $this->db->execute(
            'UPDATE `groups` SET `emergency_lockdown` = :a, `lockdown_until` = :u WHERE `chat_id` = :cid',
            [':a' => $active ? 1 : 0, ':u' => $untilUtc, ':cid' => $chatId]
        );
    }

    /**
     * List groups managed by a user (or all active groups for super admins).
     *
     * @return list<array<string, mixed>>
     */
    public function listAccessibleGroups(int $userId, bool $isSuperAdmin, int $page = 1, int $perPage = 8): array
    {
        $offset = max(0, ($page - 1) * $perPage);
        if ($isSuperAdmin) {
            return $this->db->fetchAll(
                "SELECT * FROM `groups` WHERE `is_active` = 1 ORDER BY `title` ASC LIMIT {$perPage} OFFSET {$offset}"
            );
        }

        return $this->db->fetchAll(
            "SELECT DISTINCT g.* FROM `groups` g
             LEFT JOIN `group_admins` ga ON ga.chat_id = g.chat_id AND ga.user_id = :uid1
             LEFT JOIN `group_moderators` gm ON gm.chat_id = g.chat_id AND gm.user_id = :uid2 AND gm.can_configure = 1
             WHERE g.is_active = 1 AND (g.owner_telegram_id = :uid3 OR ga.user_id IS NOT NULL OR gm.user_id IS NOT NULL)
             ORDER BY g.title ASC
             LIMIT {$perPage} OFFSET {$offset}",
            [':uid1' => $userId, ':uid2' => $userId, ':uid3' => $userId]
        );
    }

    public function countAccessibleGroups(int $userId, bool $isSuperAdmin): int
    {
        if ($isSuperAdmin) {
            return (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `groups` WHERE `is_active` = 1') ?? 0);
        }

        return (int) ($this->db->fetchColumn(
            'SELECT COUNT(DISTINCT g.chat_id) FROM `groups` g
             LEFT JOIN `group_admins` ga ON ga.chat_id = g.chat_id AND ga.user_id = :uid1
             LEFT JOIN `group_moderators` gm ON gm.chat_id = g.chat_id AND gm.user_id = :uid2 AND gm.can_configure = 1
             WHERE g.is_active = 1 AND (g.owner_telegram_id = :uid3 OR ga.user_id IS NOT NULL OR gm.user_id IS NOT NULL)',
            [':uid1' => $userId, ':uid2' => $userId, ':uid3' => $userId]
        ) ?? 0);
    }

    /**
     * Sync full administrator list from Telegram API response.
     *
     * @param list<array<string, mixed>> $members
     */
    public function syncAdmins(int $chatId, array $members): void
    {
        $ownerId = null;
        $this->db->transaction(function () use ($chatId, $members, &$ownerId): void {
            $this->db->execute('DELETE FROM `group_admins` WHERE `chat_id` = :cid', [':cid' => $chatId]);

            foreach ($members as $member) {
                $user = $member['user'] ?? [];
                $userId = (int) ($user['id'] ?? 0);
                $status = (string) ($member['status'] ?? '');
                if ($userId <= 0 || !in_array($status, ['creator', 'administrator'], true)) {
                    continue;
                }
                if ($status === 'creator') {
                    $ownerId = $userId;
                }
                $this->db->execute(
                    'INSERT INTO `group_admins`
                        (`chat_id`, `user_id`, `status`, `can_manage_chat`, `can_delete_messages`, `can_restrict_members`,
                         `can_promote_members`, `can_change_info`, `can_invite_users`, `can_pin_messages`, `custom_title`)
                     VALUES (:cid, :uid, :st, :mc, :del, :res, :pro, :info, :inv, :pin, :title)',
                    [
                        ':cid' => $chatId,
                        ':uid' => $userId,
                        ':st' => $status,
                        ':mc' => ($status === 'creator' || !empty($member['can_manage_chat'])) ? 1 : 0,
                        ':del' => ($status === 'creator' || !empty($member['can_delete_messages'])) ? 1 : 0,
                        ':res' => ($status === 'creator' || !empty($member['can_restrict_members'])) ? 1 : 0,
                        ':pro' => ($status === 'creator' || !empty($member['can_promote_members'])) ? 1 : 0,
                        ':info' => ($status === 'creator' || !empty($member['can_change_info'])) ? 1 : 0,
                        ':inv' => ($status === 'creator' || !empty($member['can_invite_users'])) ? 1 : 0,
                        ':pin' => ($status === 'creator' || !empty($member['can_pin_messages'])) ? 1 : 0,
                        ':title' => isset($member['custom_title']) ? substr((string) $member['custom_title'], 0, 64) : null,
                    ]
                );
            }

            if ($ownerId !== null) {
                $this->db->execute(
                    'UPDATE `groups` SET `owner_telegram_id` = :oid WHERE `chat_id` = :cid',
                    [':oid' => $ownerId, ':cid' => $chatId]
                );
            }
        });
    }

    /** @return list<array<string, mixed>> */
    public function getAdmins(int $chatId): array
    {
        return $this->db->fetchAll(
            'SELECT ga.*, u.first_name, u.username FROM `group_admins` ga
             LEFT JOIN `users` u ON u.telegram_id = ga.user_id
             WHERE ga.chat_id = :cid
             ORDER BY FIELD(ga.status, "creator", "administrator"), u.first_name ASC',
            [':cid' => $chatId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function getModerators(int $chatId): array
    {
        return $this->db->fetchAll(
            'SELECT gm.*, u.first_name, u.username FROM `group_moderators` gm
             LEFT JOIN `users` u ON u.telegram_id = gm.user_id
             WHERE gm.chat_id = :cid ORDER BY gm.created_at DESC',
            [':cid' => $chatId]
        );
    }

    public function addModerator(int $chatId, int $userId, int $grantedBy, bool $canUseAi = true): void
    {
        $this->db->execute(
            'INSERT INTO `group_moderators` (`chat_id`, `user_id`, `can_warn`, `can_mute`, `can_ban`, `can_kick`, `can_delete`, `can_use_ai`, `can_configure`, `granted_by`)
             VALUES (:cid, :uid, 1, 1, 0, 0, 1, :ai, 0, :by)
             ON DUPLICATE KEY UPDATE `can_use_ai` = VALUES(`can_use_ai`)',
            [':cid' => $chatId, ':uid' => $userId, ':ai' => $canUseAi ? 1 : 0, ':by' => $grantedBy]
        );
    }

    public function removeModerator(int $chatId, int $userId): void
    {
        $this->db->execute('DELETE FROM `group_moderators` WHERE `chat_id` = :cid AND `user_id` = :uid', [':cid' => $chatId, ':uid' => $userId]);
    }

    public function addExemption(int $chatId, int $userId, string $type, int $addedBy, ?string $reason = null): void
    {
        $allowed = ['trusted', 'captcha', 'links', 'media', 'spam', 'flood', 'profanity', 'ai', 'all'];
        if (!in_array($type, $allowed, true)) {
            $type = 'trusted';
        }
        $this->db->execute(
            'INSERT INTO `user_exemptions` (`chat_id`, `user_id`, `exemption_type`, `reason`, `added_by`)
             VALUES (:cid, :uid, :type, :reason, :by)
             ON DUPLICATE KEY UPDATE `reason` = VALUES(`reason`)',
            [':cid' => $chatId, ':uid' => $userId, ':type' => $type, ':reason' => $reason, ':by' => $addedBy]
        );
    }

    public function removeExemption(int $chatId, int $userId, ?string $type = null): void
    {
        if ($type !== null) {
            $this->db->execute(
                'DELETE FROM `user_exemptions` WHERE `chat_id` = :cid AND `user_id` = :uid AND `exemption_type` = :type',
                [':cid' => $chatId, ':uid' => $userId, ':type' => $type]
            );
            return;
        }
        $this->db->execute('DELETE FROM `user_exemptions` WHERE `chat_id` = :cid AND `user_id` = :uid', [':cid' => $chatId, ':uid' => $userId]);
    }

    public function isExempt(int $chatId, int $userId, string $type): bool
    {
        $row = $this->db->fetchOne(
            'SELECT `id` FROM `user_exemptions`
             WHERE `chat_id` = :cid AND `user_id` = :uid
               AND `exemption_type` IN (:t, "all", "trusted")
               AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())
             LIMIT 1',
            [':cid' => $chatId, ':uid' => $userId, ':t' => $type]
        );
        return $row !== null;
    }

    /** @return list<array<string, mixed>> */
    public function listExemptions(int $chatId, int $page = 1, int $perPage = 10): array
    {
        $offset = max(0, ($page - 1) * $perPage);
        return $this->db->fetchAll(
            "SELECT ue.*, u.first_name, u.username FROM `user_exemptions` ue
             LEFT JOIN `users` u ON u.telegram_id = ue.user_id
             WHERE ue.chat_id = :cid ORDER BY ue.created_at DESC LIMIT {$perPage} OFFSET {$offset}",
            [':cid' => $chatId]
        );
    }
}
