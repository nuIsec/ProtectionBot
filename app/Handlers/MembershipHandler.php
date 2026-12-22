<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Database\Connection;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\UserRepository;
use App\Languages\Translator;
use App\Protection\AntiRaid\AntiRaidProtection;
use App\Protection\Captcha\CaptchaProtection;
use App\Services\WelcomeService;
use App\Telegram\BotClient;

/**
 * Handles bot admin status changes (`my_chat_member`) and member join/leave events
 * (`chat_member` and service `new_chat_members` / `left_chat_member`).
 */
final class MembershipHandler
{
    public function __construct(
        private readonly Connection $db,
        private readonly BotClient $bot,
        private readonly GroupRepository $groupRepo,
        private readonly UserRepository $userRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly AntiRaidProtection $antiRaid,
        private readonly CaptchaProtection $captcha,
        private readonly WelcomeService $welcome,
        private readonly Translator $translator
    ) {}

    /** @param array<string, mixed> $update */
    public function handleMyChatMember(array $update): void
    {
        $chat = $update['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId >= 0) {
            return;
        }

        $newMember = $update['new_chat_member'] ?? [];
        $status = (string) ($newMember['status'] ?? '');

        if (in_array($status, ['left', 'kicked'], true)) {
            $this->groupRepo->setInactive($chatId);
            return;
        }

        $this->groupRepo->ensureGroup($chat);
        $isAdmin = in_array($status, ['administrator', 'creator'], true);
        $perms = [
            'is_admin' => $isAdmin,
            'can_delete_messages' => !empty($newMember['can_delete_messages']),
            'can_restrict_members' => !empty($newMember['can_restrict_members']),
            'can_invite_users' => !empty($newMember['can_invite_users']),
            'can_promote_members' => !empty($newMember['can_promote_members']),
            'can_pin_messages' => !empty($newMember['can_pin_messages']),
        ];
        $this->groupRepo->updateBotPermissions($chatId, $perms);

        // Sync real administrators and member count
        $adminsRes = $this->bot->getChatAdministrators($chatId);
        if (($adminsRes['ok'] ?? false) === true && is_array($adminsRes['result'] ?? null)) {
            $this->groupRepo->syncAdmins($chatId, $adminsRes['result']);
        }
        $countRes = $this->bot->getChatMemberCount($chatId);
        if (($countRes['ok'] ?? false) === true && is_numeric($countRes['result'] ?? null)) {
            $this->groupRepo->updateMemberCount($chatId, (int) $countRes['result']);
        }

        // Privately warn group owner if required permissions are missing
        if (!$isAdmin || !$perms['can_delete_messages'] || !$perms['can_restrict_members']) {
            $gs = $this->settingsRepo->getGroupSettings($chatId);
            $group = $this->groupRepo->find($chatId) ?? [];
            $ownerId = (int) ($group['owner_telegram_id'] ?? ($update['from']['id'] ?? 0));
            if ((int) ($gs['notify_owner_missing_perms'] ?? 1) === 1 && $ownerId > 0) {
                $lang = $this->translator->normalizeLang($this->userRepo->getLanguage($ownerId));
                $msg = $this->translator->get('groups.missing_perms_owner', $lang, ['group' => (string) ($chat['title'] ?? $chatId)]);
                $this->bot->sendMessage($ownerId, $msg);
            }
        }
    }

    /** @param array<string, mixed> $update */
    public function handleChatMember(array $update): void
    {
        $chat = $update['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId >= 0) {
            return;
        }
        $this->groupRepo->ensureGroup($chat);

        $oldStatus = (string) ($update['old_chat_member']['status'] ?? '');
        $newStatus = (string) ($update['new_chat_member']['status'] ?? '');
        $member = $update['new_chat_member']['user'] ?? [];
        if (!is_array($member) || empty($member['id'])) {
            return;
        }

        $joined = in_array($oldStatus, ['left', 'kicked'], true) && in_array($newStatus, ['member', 'restricted'], true);
        $left = in_array($oldStatus, ['member', 'restricted'], true) && in_array($newStatus, ['left', 'kicked'], true);

        if ($joined) {
            $this->onMemberJoined($chatId, $member, $update['from'] ?? []);
        } elseif ($left) {
            $this->onMemberLeft($chatId, $member);
        }
    }

    /**
     * Handles member leave with 60s deduplication across simultaneous `chat_member` + `left_chat_member` deliveries.
     *
     * @param array<string, mixed> $member
     */
    public function onMemberLeft(int $chatId, array $member): void
    {
        $userId = (int) ($member['id'] ?? 0);
        if ($chatId >= 0 || $userId <= 0) {
            return;
        }

        $alreadyHandled = (int) ($this->db->fetchColumn(
            "SELECT COUNT(*) FROM `flood_tracker`
             WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'leave_dedup'
               AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)",
            [':cid' => $chatId, ':uid' => $userId]
        ) ?? 0);
        if ($alreadyHandled > 0) {
            return;
        }
        $this->db->execute(
            "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`) VALUES (:cid, :uid, 'leave_dedup', NULL)",
            [':cid' => $chatId, ':uid' => $userId]
        );

        // Refresh cached member count
        $countRes = $this->bot->getChatMemberCount($chatId);
        if (($countRes['ok'] ?? false) === true && is_numeric($countRes['result'] ?? null)) {
            $this->groupRepo->updateMemberCount($chatId, (int) $countRes['result']);
        }

        $this->welcome->sendGoodbye($chatId, $member);
    }

    /**
     * @param array<string, mixed> $member
     * @param array<string, mixed> $inviter
     */
    public function onMemberJoined(int $chatId, array $member, array $inviter = []): void
    {
        $userId = (int) ($member['id'] ?? 0);
        if ($userId <= 0) {
            return;
        }

        // Deduplicate simultaneous Telegram `chat_member` + `new_chat_members` join deliveries (60s window)
        $alreadyHandled = (int) ($this->db->fetchColumn(
            "SELECT COUNT(*) FROM `flood_tracker`
             WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'join_dedup'
               AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)",
            [':cid' => $chatId, ':uid' => $userId]
        ) ?? 0);
        if ($alreadyHandled > 0) {
            return;
        }
        $this->db->execute(
            "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`) VALUES (:cid, :uid, 'join_dedup', NULL)",
            [':cid' => $chatId, ':uid' => $userId]
        );

        $this->userRepo->upsertFromTelegram($member);
        $prot = $this->settingsRepo->getProtection($chatId);

        // Block unwanted bots ONLY when account protection is enabled AND account_block_bots is enabled
        if (!empty($member['is_bot'])
            && (int) ($prot['account_enabled'] ?? 0) === 1
            && (int) ($prot['account_block_bots'] ?? 0) === 1
        ) {
            $this->bot->banChatMember($chatId, $userId);
            return;
        }

        // Anti-raid check
        $raid = $this->antiRaid->handleJoin($chatId, $member);
        if ($raid['kicked']) {
            return;
        }

        // Update cached member count
        $countRes = $this->bot->getChatMemberCount($chatId);
        if (($countRes['ok'] ?? false) === true && is_numeric($countRes['result'] ?? null)) {
            $this->groupRepo->updateMemberCount($chatId, (int) $countRes['result']);
        }

        // Launch CAPTCHA (or escalated CAPTCHA during raid)
        $challenged = $this->captcha->challengeNewMember($chatId, $member, $raid['escalate_captcha']);

        // Send Welcome message (always when enabled; integrates cleanly with CAPTCHA)
        $wel = $this->settingsRepo->getWelcome($chatId);
        if (!$challenged || (int) ($wel['integrate_captcha'] ?? 1) === 1) {
            $this->welcome->sendWelcome($chatId, $member);
        }
    }
}
