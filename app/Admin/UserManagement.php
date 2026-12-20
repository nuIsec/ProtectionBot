<?php

declare(strict_types=1);

namespace App\Admin;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\UserRepository;
use App\Languages\Translator;
use App\Security\InputSanitizer;
use App\Telegram\Keyboard;

/**
 * Telegram-native User & Administrator Management:
 * Admins, Bot Moderators, Trusted/Exempted Users, Muted, Banned, and User Lookup/History/Actions.
 */
final class UserManagement
{
    public function __construct(
        private readonly AdminPanel $adminPanel,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationRepository $modRepo,
        private readonly UserRepository $userRepo,
        private readonly Translator $translator
    ) {}

    public function showHub(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $group = $this->groupRepo->find($groupId) ?? [];
        $text = $this->translator->get('users.title', $lang, ['group' => InputSanitizer::escapeHtml((string) ($group['title'] ?? $groupId))]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('users.admins', $lang), "ul:{$groupId}:adm"),
                Keyboard::btn($this->translator->get('users.moderators', $lang), "ul:{$groupId}:mod"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('users.trusted', $lang), "ul:{$groupId}:tru"),
                Keyboard::btn($this->translator->get('users.muted', $lang), "ul:{$groupId}:mut"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('users.banned', $lang), "ul:{$groupId}:ban"),
                Keyboard::btn($this->translator->get('users.lookup', $lang), "ui:{$groupId}:look"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('users.add_mod', $lang), "ui:{$groupId}:amod"),
                Keyboard::btn($this->translator->get('users.add_trusted', $lang), "ui:{$groupId}:atru"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");

        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showList(int $groupId, string $role, int $chatId, ?int $messageId, string $lang): void
    {
        $kb = Keyboard::make();
        $lines = [];

        switch ($role) {
            case 'adm':
                $title = $this->translator->get('users.admins', $lang);
                foreach ($this->groupRepo->getAdmins($groupId) as $r) {
                    $badge = ($r['status'] === 'creator') ? '👑' : '🛡';
                    $name = InputSanitizer::escapeHtml((string) ($r['first_name'] ?: $r['user_id']));
                    $lines[] = "{$badge} {$name} (<code>{$r['user_id']}</code>)";
                }
                break;

            case 'mod':
                $title = $this->translator->get('users.moderators', $lang);
                foreach ($this->groupRepo->getModerators($groupId) as $r) {
                    $uid = (int) $r['user_id'];
                    $name = (string) ($r['first_name'] ?: $uid);
                    $kb->row([Keyboard::btn("🗑 {$name} ({$uid})", "ur:{$groupId}:mod:{$uid}")]);
                }
                break;

            case 'tru':
                $title = $this->translator->get('users.trusted', $lang);
                foreach ($this->groupRepo->listExemptions($groupId) as $r) {
                    $uid = (int) $r['user_id'];
                    $name = (string) ($r['first_name'] ?: $uid);
                    $kb->row([Keyboard::btn("🗑 {$name} ({$r['exemption_type']})", "ur:{$groupId}:tru:{$uid}")]);
                }
                break;

            case 'mut':
                $title = $this->translator->get('users.muted', $lang);
                foreach ($this->modRepo->getActiveMutes($groupId) as $r) {
                    $uid = (int) $r['user_id'];
                    $name = (string) ($r['first_name'] ?: $uid);
                    $kb->row([Keyboard::btn("🔊 {$name} ({$uid})", "ua:{$groupId}:{$uid}:unmute")]);
                }
                break;

            case 'ban':
                $title = $this->translator->get('users.banned', $lang);
                foreach ($this->modRepo->getActiveBans($groupId) as $r) {
                    $uid = (int) $r['user_id'];
                    $name = (string) ($r['first_name'] ?: $uid);
                    $kb->row([Keyboard::btn("✅ {$name} ({$uid})", "ua:{$groupId}:{$uid}:unban")]);
                }
                break;

            default:
                $title = $this->translator->get('users.admins', $lang);
                break;
        }

        $body = "<b>{$title}</b>\n\n" . ($lines !== [] ? implode("\n", $lines) : '');
        if ($lines === [] && count($kb->toArray()['inline_keyboard']) === 0) {
            $body .= $this->translator->get('common.none', $lang);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:usr");
        $this->adminPanel->render($chatId, $messageId, $body, $kb, $lang);
    }

    public function showUserProfile(int $groupId, int $targetUserId, int $chatId, ?int $messageId, string $lang): void
    {
        $user = $this->userRepo->findByTelegramId($targetUserId);
        $name = InputSanitizer::escapeHtml((string) ($user['first_name'] ?? $targetUserId));
        $warns = $this->modRepo->countActiveWarnings($groupId, $targetUserId);
        $historyRows = $this->modRepo->getUserHistory($groupId, $targetUserId, 6);

        $historyLines = [];
        foreach ($historyRows as $h) {
            $historyLines[] = "• <code>{$h['action_type']}</code> ({$h['source']}) — {$h['created_at']}";
        }
        $historyText = $historyLines !== [] ? implode("\n", $historyLines) : $this->translator->get('common.none', $lang);

        $text = $this->translator->get('users.profile', $lang, [
            'name' => $name,
            'id' => $targetUserId,
            'warns' => $warns,
            'history' => $historyText,
        ]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('users.btn_warn', $lang), "ua:{$groupId}:{$targetUserId}:warn"),
                Keyboard::btn($this->translator->get('users.btn_unwarn', $lang), "ua:{$groupId}:{$targetUserId}:unwarn"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('users.btn_mute_1h', $lang), "ua:{$groupId}:{$targetUserId}:mute1h"),
                Keyboard::btn($this->translator->get('users.btn_unmute', $lang), "ua:{$groupId}:{$targetUserId}:unmute"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('users.btn_kick', $lang), "ua:{$groupId}:{$targetUserId}:kick"),
                Keyboard::btn($this->translator->get('users.btn_ban', $lang), "ua:{$groupId}:{$targetUserId}:ban"),
            ])
            ->row([Keyboard::btn($this->translator->get('users.btn_unban', $lang), "ua:{$groupId}:{$targetUserId}:unban")])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:usr");

        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }
}
