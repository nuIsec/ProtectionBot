<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\SettingsRepository;
use App\Languages\Translator;
use App\Logging\Logger;
use App\Security\InputSanitizer;
use App\Telegram\BotClient;
use App\Telegram\MessageFormatter;

/**
 * Executes group moderation actions (warn, unwarn, mute, temp mute, unmute,
 * ban, temp ban, unban, kick, delete, restrict media/links), records expiration
 * from the exact issue timestamp, schedules automatic restoration, and forwards
 * structured entries to the group's private moderation log channel.
 */
final class ModerationService
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly ModerationRepository $modRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly Translator $translator,
        private readonly Logger $logger
    ) {}

    public function deleteMessage(int $chatId, int $messageId, ?int $actorId = null, string $source = 'protection', ?int $targetUserId = null, ?string $module = null): bool
    {
        $res = $this->bot->deleteMessage($chatId, $messageId);
        $ok = ($res['ok'] ?? false) === true;
        if ($ok) {
            $this->logger->logMessageEvent($chatId, $targetUserId, $messageId, 'message', 'deleted', $module);
            if ($targetUserId !== null) {
                $nowUtc = gmdate('Y-m-d H:i:s');
                $this->modRepo->recordAction($chatId, $targetUserId, $actorId, $source, 'delete', $module, null, $nowUtc, null, $messageId);
            }
        }
        return $ok;
    }

    /**
     * @return array{ok: bool, warnings: int, escalated_action: string|null}
     */
    public function warn(
        int $chatId,
        int $targetUserId,
        string $targetName,
        ?int $actorId,
        string $source,
        ?string $reason,
        ?int $messageId = null,
        ?string $lang = null,
        bool $sendNotice = true,
        ?int $maxWarningsOverride = null
    ): array {
        $groupSettings = $this->settingsRepo->getGroupSettings($chatId);
        $groupLang = $this->translator->normalizeLang($lang ?? $this->groupRepo->getLanguage($chatId));
        $expiryHours = (int) ($groupSettings['warn_expiry_hours'] ?? 168);
        $maxWarnings = $maxWarningsOverride ?? max(1, (int) ($groupSettings['max_warnings'] ?? 3));

        $warnings = $this->modRepo->addWarning($chatId, $targetUserId, $actorId, $source, $reason, $expiryHours);
        $nowUtc = gmdate('Y-m-d H:i:s');
        $this->modRepo->recordAction($chatId, $targetUserId, $actorId, $source, 'warn', $reason, null, $nowUtc, null, $messageId);

        $mention = MessageFormatter::userMention($targetUserId, $targetName);
        $safeReason = InputSanitizer::escapeHtml($reason ?? $this->translator->get('mod.reason_policy', $groupLang));

        if ($sendNotice) {
            $text = $this->translator->get('mod.warn_notice', $groupLang, [
                'user' => $mention,
                'count' => $warnings,
                'max' => $maxWarnings,
                'reason' => $safeReason,
            ]);
            $sent = $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($text, $groupLang));
            $autoDel = (int) ($groupSettings['delete_warn_notice_after'] ?? 0);
            if ($autoDel > 0 && isset($sent['result']['message_id'])) {
                $this->modRepo->scheduleTask(
                    'delete_message',
                    $chatId,
                    null,
                    ['message_id' => (int) $sent['result']['message_id']],
                    gmdate('Y-m-d H:i:s', time() + $autoDel)
                );
            }
        }

        $this->sendLogChannel($chatId, 'WARN', $targetUserId, $targetName, $actorId, "{$warnings}/{$maxWarnings} - {$safeReason}");

        $escalated = null;
        if ($warnings >= $maxWarnings) {
            $warnAction = (string) ($groupSettings['warn_action'] ?? 'mute');
            if ($warnAction === 'mute') {
                $mins = max(1, (int) ($groupSettings['warn_mute_minutes'] ?? 60));
                $this->mute($chatId, $targetUserId, $targetName, $actorId, $source, 'max_warnings', $mins * 60, time(), 'all', $groupLang);
                $escalated = 'mute';
            } elseif ($warnAction === 'kick') {
                $this->kick($chatId, $targetUserId, $targetName, $actorId, $source, 'max_warnings');
                $escalated = 'kick';
            } elseif ($warnAction === 'ban') {
                $mins = (int) ($groupSettings['warn_ban_minutes'] ?? 0);
                $this->ban($chatId, $targetUserId, $targetName, $actorId, $source, 'max_warnings', $mins * 60, time(), false);
                $escalated = 'ban';
            }
            if ($escalated !== null) {
                $this->modRepo->resetWarnings($chatId, $targetUserId);
            }
        }

        return ['ok' => true, 'warnings' => $warnings, 'escalated_action' => $escalated];
    }

    public function unwarn(int $chatId, int $targetUserId, ?int $actorId = null): bool
    {
        $removed = $this->modRepo->removeLatestWarning($chatId, $targetUserId);
        if ($removed) {
            $this->modRepo->recordAction($chatId, $targetUserId, $actorId, 'admin', 'unwarn', null, null, gmdate('Y-m-d H:i:s'), null);
        }
        return $removed;
    }

    /**
     * Mutes or restricts specific permissions.
     * IMPORTANT: Expiration timestamp is ALWAYS computed from $issuedTimestamp (when the instruction was issued).
     */
    public function mute(
        int $chatId,
        int $targetUserId,
        string $targetName,
        ?int $actorId,
        string $source,
        ?string $reason,
        int $durationSeconds = 0,
        ?int $issuedTimestamp = null,
        string $scope = 'all',
        ?string $lang = null
    ): bool {
        $issuedTs = $issuedTimestamp ?? time();
        $issuedAtUtc = gmdate('Y-m-d H:i:s', $issuedTs);
        $untilDate = $durationSeconds > 0 ? ($issuedTs + $durationSeconds) : 0;
        $expiresAtUtc = $durationSeconds > 0 ? gmdate('Y-m-d H:i:s', $untilDate) : null;

        $permissions = $this->buildPermissionsForScope($scope, false);
        // Note: Telegram treats until_date < 30s or > 366d as permanent; pass until_date directly when valid.
        $tgUntil = ($durationSeconds >= 30 && $durationSeconds <= 365 * 86400) ? $untilDate : 0;
        $res = $this->bot->restrictChatMember($chatId, $targetUserId, $permissions, $tgUntil);
        if (($res['ok'] ?? false) !== true) {
            return false;
        }

        $this->modRepo->recordMute($chatId, $targetUserId, $actorId, $scope, $reason, $issuedAtUtc, $expiresAtUtc);
        $this->modRepo->recordAction(
            $chatId,
            $targetUserId,
            $actorId,
            $source,
            $scope === 'all' ? 'mute' : "restrict_{$scope}",
            $reason,
            $durationSeconds > 0 ? $durationSeconds : null,
            $issuedAtUtc,
            $expiresAtUtc
        );

        $this->modRepo->cancelPendingTasks('unmute_user', $chatId, $targetUserId);
        if ($expiresAtUtc !== null) {
            $this->modRepo->scheduleTask(
                'unmute_user',
                $chatId,
                $targetUserId,
                ['scope' => $scope],
                $expiresAtUtc
            );
        }

        $groupLang = $this->translator->normalizeLang($lang ?? $this->groupRepo->getLanguage($chatId));
        $durLabel = MessageFormatter::formatDuration($durationSeconds, $groupLang);
        $this->sendLogChannel($chatId, 'MUTE', $targetUserId, $targetName, $actorId, "{$scope} / {$durLabel} - " . ($reason ?? ''));

        return true;
    }

    public function unmute(int $chatId, int $targetUserId, string $targetName = '', ?int $actorId = null, string $source = 'admin'): bool
    {
        $permissions = $this->buildPermissionsForScope('all', true);
        $res = $this->bot->restrictChatMember($chatId, $targetUserId, $permissions, 0);
        if (($res['ok'] ?? false) !== true) {
            return false;
        }
        $this->modRepo->deactivateMute($chatId, $targetUserId);
        $this->modRepo->cancelPendingTasks('unmute_user', $chatId, $targetUserId);
        $this->modRepo->recordAction($chatId, $targetUserId, $actorId, $source, 'unmute', null, null, gmdate('Y-m-d H:i:s'), null);
        $this->sendLogChannel($chatId, 'UNMUTE', $targetUserId, $targetName, $actorId, '');
        return true;
    }

    public function ban(
        int $chatId,
        int $targetUserId,
        string $targetName,
        ?int $actorId,
        string $source,
        ?string $reason,
        int $durationSeconds = 0,
        ?int $issuedTimestamp = null,
        bool $revokeMessages = false
    ): bool {
        $issuedTs = $issuedTimestamp ?? time();
        $issuedAtUtc = gmdate('Y-m-d H:i:s', $issuedTs);
        $untilDate = $durationSeconds > 0 ? ($issuedTs + $durationSeconds) : 0;
        $expiresAtUtc = $durationSeconds > 0 ? gmdate('Y-m-d H:i:s', $untilDate) : null;

        $tgUntil = ($durationSeconds >= 30 && $durationSeconds <= 365 * 86400) ? $untilDate : 0;
        $res = $this->bot->banChatMember($chatId, $targetUserId, $tgUntil, $revokeMessages);
        if (($res['ok'] ?? false) !== true) {
            return false;
        }

        $this->modRepo->recordBan($chatId, $targetUserId, $actorId, $reason, $issuedAtUtc, $expiresAtUtc);
        $this->modRepo->recordAction($chatId, $targetUserId, $actorId, $source, 'ban', $reason, $durationSeconds > 0 ? $durationSeconds : null, $issuedAtUtc, $expiresAtUtc);

        $this->modRepo->cancelPendingTasks('unban_user', $chatId, $targetUserId);
        if ($expiresAtUtc !== null) {
            $this->modRepo->scheduleTask('unban_user', $chatId, $targetUserId, [], $expiresAtUtc);
        }

        $this->sendLogChannel($chatId, 'BAN', $targetUserId, $targetName, $actorId, (string) ($reason ?? ''));
        return true;
    }

    public function unban(int $chatId, int $targetUserId, string $targetName = '', ?int $actorId = null, string $source = 'admin'): bool
    {
        $res = $this->bot->unbanChatMember($chatId, $targetUserId, true);
        if (($res['ok'] ?? false) !== true) {
            return false;
        }
        $this->modRepo->deactivateBan($chatId, $targetUserId);
        $this->modRepo->cancelPendingTasks('unban_user', $chatId, $targetUserId);
        $this->modRepo->recordAction($chatId, $targetUserId, $actorId, $source, 'unban', null, null, gmdate('Y-m-d H:i:s'), null);
        $this->sendLogChannel($chatId, 'UNBAN', $targetUserId, $targetName, $actorId, '');
        return true;
    }

    public function kick(int $chatId, int $targetUserId, string $targetName = '', ?int $actorId = null, string $source = 'admin', ?string $reason = null): bool
    {
        $banRes = $this->bot->banChatMember($chatId, $targetUserId, 0, false);
        if (($banRes['ok'] ?? false) !== true) {
            return false;
        }
        $this->bot->unbanChatMember($chatId, $targetUserId, true);
        $this->modRepo->recordAction($chatId, $targetUserId, $actorId, $source, 'kick', $reason, null, gmdate('Y-m-d H:i:s'), null);
        $this->sendLogChannel($chatId, 'KICK', $targetUserId, $targetName, $actorId, (string) ($reason ?? ''));
        return true;
    }

    /**
     * @return array<string, bool>
     */
    private function buildPermissionsForScope(string $scope, bool $allow): array
    {
        if ($scope === 'all' || $allow) {
            return [
                'can_send_messages' => $allow,
                'can_send_audios' => $allow,
                'can_send_documents' => $allow,
                'can_send_photos' => $allow,
                'can_send_videos' => $allow,
                'can_send_video_notes' => $allow,
                'can_send_voice_notes' => $allow,
                'can_send_polls' => $allow,
                'can_send_other_messages' => $allow,
                'can_add_web_page_previews' => $allow,
                'can_change_info' => false,
                'can_invite_users' => $allow,
                'can_pin_messages' => false,
            ];
        }

        // Targeted restriction scopes (used by AI natural language commands)
        $base = $this->buildPermissionsForScope('all', true);
        return match ($scope) {
            'media' => array_merge($base, [
                'can_send_photos' => false,
                'can_send_videos' => false,
                'can_send_audios' => false,
                'can_send_documents' => false,
                'can_send_video_notes' => false,
                'can_send_voice_notes' => false,
                'can_send_other_messages' => false,
            ]),
            'photos' => array_merge($base, ['can_send_photos' => false]),
            'videos' => array_merge($base, ['can_send_videos' => false]),
            'links' => array_merge($base, ['can_add_web_page_previews' => false]),
            'stickers' => array_merge($base, ['can_send_other_messages' => false]),
            default => $this->buildPermissionsForScope('all', false),
        };
    }

    private function sendLogChannel(int $chatId, string $event, int $targetUserId, string $targetName, ?int $actorId, string $details): void
    {
        $group = $this->groupRepo->find($chatId);
        $logChannelId = isset($group['log_channel_id']) ? (int) $group['log_channel_id'] : 0;
        if ($logChannelId === 0) {
            return;
        }

        $safeGroup = InputSanitizer::escapeHtml((string) ($group['title'] ?? (string) $chatId));
        $safeTarget = MessageFormatter::userMention($targetUserId, $targetName);
        $safeActor = $actorId !== null ? "<code>{$actorId}</code>" : 'System';
        $safeDetails = InputSanitizer::escapeHtml(mb_substr($details, 0, 300, 'UTF-8'));

        $text = "🛡 <b>{$event}</b>\n"
            . "👥 Group: <b>{$safeGroup}</b>\n"
            . "👤 Target: {$safeTarget} (<code>{$targetUserId}</code>)\n"
            . "👮 Actor: {$safeActor}\n"
            . ($safeDetails !== '' ? "📝 {$safeDetails}\n" : '')
            . "🕒 <code>" . gmdate('Y-m-d H:i:s') . " UTC</code>";

        $this->bot->sendMessage($logChannelId, $text);
    }
}
