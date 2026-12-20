<?php

declare(strict_types=1);

namespace App\AI;

use App\Database\Repositories\AiRepository;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\SettingsRepository;
use App\Languages\Translator;
use App\Moderation\ModerationService;
use App\Security\Authorization;
use App\Security\InputSanitizer;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Orchestrates:
 *  1) Autonomous & Hybrid AI moderation (conservative confidence + escalation buttons)
 *  2) Natural-language admin reply moderation (multilingual AR/EN/ES/ZH/RU, exact issue timestamp)
 */
final class ModerationEngine
{
    public function __construct(
        private readonly AIManager $aiManager,
        private readonly ContextManager $context,
        private readonly ActionParser $parser,
        private readonly PermissionValidator $validator,
        private readonly AiRepository $aiRepo,
        private readonly GroupRepository $groupRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly ModerationRepository $modRepo,
        private readonly ModerationService $moderation,
        private readonly Authorization $auth,
        private readonly BotClient $bot,
        private readonly Translator $translator
    ) {}

    /**
     * Handles an administrator replying to an offending message with a natural-language instruction.
     *
     * @param array<string, mixed> $message
     */
    public function handleAdminReplyCommand(int $chatId, array $message, int $issuedTimestamp): bool
    {
        $reply = $message['reply_to_message'] ?? null;
        if (!is_array($reply)) {
            return false;
        }
        $text = trim((string) ($message['text'] ?? ''));
        if ($text === '' || str_starts_with($text, '/')) {
            return false;
        }

        // Only consider messages from authorized actors (prevents wasting AI tokens on ordinary member replies)
        $actor = $message['from'] ?? [];
        $actorId = (int) ($actor['id'] ?? 0);
        if ($actorId <= 0) {
            return false;
        }

        $aiSettings = $this->aiRepo->getGroupSettings($chatId);
        if ((int) ($aiSettings['is_enabled'] ?? 0) !== 1) {
            return false;
        }
        $mode = (string) ($aiSettings['mode'] ?? 'admin_requested');
        if ($mode === 'autonomous') {
            return false;
        }

        $isAuthorizedCandidate = $this->auth->isSuperAdmin($actorId)
            || $this->auth->isTelegramAdmin($chatId, $actorId)
            || $this->aiRepo->hasExplicitAiPermission($chatId, $actorId, 'can_request_moderation');
        if (!$isAuthorizedCandidate) {
            return false;
        }

        // Lightweight multilingual intent pre-filter so normal admin chat replies don't trigger AI calls
        if (!$this->looksLikeModerationInstruction($text)) {
            return false;
        }

        $assignment = $this->aiRepo->getGroupAssignment($chatId);
        if ($assignment === null) {
            return false;
        }

        $groupLang = $this->translator->normalizeLang((string) ($aiSettings['response_language'] ?? $this->groupRepo->getLanguage($chatId)));
        $sysPrompt = $this->context->buildAdminCommandSystemPrompt($aiSettings, $groupLang);
        $userPrompt = "Administrator instruction:\n" . InputSanitizer::fenceUntrusted($text, 400);

        $res = $this->aiManager->completeForOwner(
            (int) $assignment['authorized_key_owner_id'],
            $sysPrompt,
            $userPrompt,
            (string) $assignment['provider_slug'],
            $assignment['api_key_id'] !== null ? (int) $assignment['api_key_id'] : null,
            $assignment['model_id'] !== null ? (string) $assignment['model_id'] : null
        );

        $targetUser = $reply['from'] ?? [];
        $targetUserId = (int) ($targetUser['id'] ?? 0);
        $targetName = trim((string) ($targetUser['first_name'] ?? ''));
        $targetMsgId = (int) ($reply['message_id'] ?? 0);
        $adminMsgId = (int) ($message['message_id'] ?? 0);

        if (!$res['ok']) {
            $this->aiRepo->logModerationDecision(
                $chatId, 'admin_reply', $res['provider'], $res['model'], $actorId, $targetUserId,
                $targetMsgId, null, null, null, null, 'error', $res['error'], $res['latency_ms']
            );
            return false;
        }

        $parsed = $this->parser->parseAdminCommand($res['content'], $text, $groupLang);
        if ($parsed['action'] === 'none') {
            return false;
        }

        // Mandatory deterministic 8-point validation
        $check = $this->validator->validateAdminRequestedAction($chatId, $actorId, $targetUserId, $parsed['action'], $aiSettings);
        if (!$check['allowed']) {
            $this->aiRepo->logModerationDecision(
                $chatId, 'admin_reply', $res['provider'], $res['model'], $actorId, $targetUserId,
                $targetMsgId, $parsed['action'], null, $parsed['confidence'], null, 'rejected_auth', $check['reason'], $res['latency_ms']
            );
            return true;
        }

        // Execute approved moderation action using the EXACT issue timestamp from the admin message!
        $executed = $this->executeAdminAction($chatId, $targetUserId, $targetName, $targetMsgId, $actorId, $parsed, $issuedTimestamp);

        $groupSettings = $this->settingsRepo->getGroupSettings($chatId);
        if ($executed && (int) ($groupSettings['delete_admin_ai_command'] ?? 1) === 1 && $adminMsgId > 0) {
            $this->bot->deleteMessage($chatId, $adminMsgId);
        }

        $this->aiRepo->logModerationDecision(
            $chatId, 'admin_reply', $res['provider'], $res['model'], $actorId, $targetUserId,
            $targetMsgId, $parsed['action'], $executed ? $parsed['action'] : null,
            $parsed['confidence'], null, $executed ? 'executed' : 'rejected_policy', $parsed['reason'], $res['latency_ms']
        );

        $confirmLang = $parsed['language'];
        if ($executed) {
            $confirm = $parsed['confirmation'] !== ''
                ? InputSanitizer::escapeHtml($parsed['confirmation'])
                : $this->translator->get('mod.action_done_short', $confirmLang);
            $sent = $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($confirm, $confirmLang));
            $autoDel = (int) ($groupSettings['auto_delete_bot_notices_sec'] ?? 0);
            if ($autoDel > 0 && isset($sent['result']['message_id'])) {
                $this->modRepo->scheduleTask(
                    'delete_message',
                    $chatId,
                    null,
                    ['message_id' => (int) $sent['result']['message_id']],
                    gmdate('Y-m-d H:i:s', time() + $autoDel)
                );
            }
        } else {
            $this->bot->sendMessage($chatId, $this->translator->get('mod.action_failed', $confirmLang));
        }

        return true;
    }

    /**
     * Autonomous / Hybrid AI moderation evaluation for regular member messages.
     *
     * @param array<string, mixed> $message
     */
    public function evaluateAutonomous(int $chatId, array $message): bool
    {
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        if ($text === '' || mb_strlen($text, 'UTF-8') < 4) {
            return false;
        }

        $aiSettings = $this->aiRepo->getGroupSettings($chatId);
        if ((int) ($aiSettings['is_enabled'] ?? 0) !== 1) {
            return false;
        }
        $mode = (string) ($aiSettings['mode'] ?? 'admin_requested');
        if (!in_array($mode, ['autonomous', 'hybrid'], true)) {
            return false;
        }

        $user = $message['from'] ?? [];
        $targetUserId = (int) ($user['id'] ?? 0);
        $targetName = trim((string) ($user['first_name'] ?? ''));
        $msgId = (int) ($message['message_id'] ?? 0);

        if ($this->groupRepo->isExempt($chatId, $targetUserId, 'ai')) {
            return false;
        }
        if ((int) ($aiSettings['exempt_admins'] ?? 1) === 1 && ($this->auth->isSuperAdmin($targetUserId) || $this->auth->isTelegramAdmin($chatId, $targetUserId))) {
            return false;
        }

        $assignment = $this->aiRepo->getGroupAssignment($chatId);
        if ($assignment === null) {
            return false;
        }

        $groupLang = $this->translator->normalizeLang((string) ($aiSettings['response_language'] ?? $this->groupRepo->getLanguage($chatId)));
        $sysPrompt = $this->context->buildAutonomousSystemPrompt($aiSettings, $groupLang);
        $userPrompt = "Analyze this group message:\n" . InputSanitizer::fenceUntrusted($text, 1000);

        $res = $this->aiManager->completeForOwner(
            (int) $assignment['authorized_key_owner_id'],
            $sysPrompt,
            $userPrompt,
            (string) $assignment['provider_slug'],
            $assignment['api_key_id'] !== null ? (int) $assignment['api_key_id'] : null,
            $assignment['model_id'] !== null ? (string) $assignment['model_id'] : null
        );

        if (!$res['ok']) {
            $this->aiRepo->logModerationDecision(
                $chatId, 'autonomous', $res['provider'], $res['model'], null, $targetUserId,
                $msgId, null, null, null, null, 'error', $res['error'], $res['latency_ms']
            );
            return false;
        }

        $parsed = $this->parser->parseAutoModeration($res['content'], $groupLang);
        if ($parsed['action'] === 'none') {
            $this->aiRepo->logModerationDecision(
                $chatId, 'autonomous', $res['provider'], $res['model'], null, $targetUserId,
                $msgId, 'none', null, $parsed['confidence'], $parsed['category'], 'no_action', $parsed['reason'], $res['latency_ms']
            );
            return false;
        }

        $check = $this->validator->validateAutonomousAction(
            $chatId, $targetUserId, $parsed['action'], $parsed['category'], $parsed['confidence'], $aiSettings
        );

        // Escalate low-confidence cases to group log channel / owner instead of irreversible auto-punishment
        if (!$check['allowed']) {
            if ($check['code'] === 'low_confidence' && $parsed['confidence'] >= 0.45) {
                $this->escalateCase($chatId, $targetUserId, $msgId, $parsed['action'], $parsed['category'], $parsed['confidence'], $text, $groupLang);
                $this->aiRepo->logModerationDecision(
                    $chatId, 'autonomous', $res['provider'], $res['model'], null, $targetUserId,
                    $msgId, $parsed['action'], null, $parsed['confidence'], $parsed['category'], 'escalated', $parsed['reason'], $res['latency_ms']
                );
            } else {
                $this->aiRepo->logModerationDecision(
                    $chatId, 'autonomous', $res['provider'], $res['model'], null, $targetUserId,
                    $msgId, $parsed['action'], null, $parsed['confidence'], $parsed['category'], 'rejected_policy', $check['reason'], $res['latency_ms']
                );
            }
            return false;
        }

        if ((int) ($aiSettings['auto_delete'] ?? 1) === 1) {
            $this->moderation->deleteMessage($chatId, $msgId, null, 'ai_auto', $targetUserId, 'ai_' . $parsed['category']);
        }

        if ($parsed['action'] === 'warn' || ($parsed['action'] === 'delete' && (int) ($aiSettings['auto_warn'] ?? 1) === 1)) {
            $maxWarns = max(1, (int) ($aiSettings['max_warnings'] ?? 3));
            $this->moderation->warn($chatId, $targetUserId, $targetName, null, 'ai_auto', $parsed['reason'] ?: $parsed['category'], $msgId, $groupLang, true, $maxWarns);
        } elseif ($parsed['action'] === 'mute') {
            $mins = max(1, (int) ($aiSettings['mute_duration_minutes'] ?? 60));
            $this->moderation->mute($chatId, $targetUserId, $targetName, null, 'ai_auto', $parsed['reason'] ?: $parsed['category'], $mins * 60, time(), 'all', $groupLang);
        }

        $this->aiRepo->logModerationDecision(
            $chatId, 'autonomous', $res['provider'], $res['model'], null, $targetUserId,
            $msgId, $parsed['action'], $parsed['action'], $parsed['confidence'], $parsed['category'], 'executed', $parsed['reason'], $res['latency_ms']
        );

        return true;
    }

    /**
     * @param array{action: string, duration_seconds: int, delete_target: bool, reason: string, language: string, confirmation: string, confidence: float} $parsed
     */
    private function executeAdminAction(int $chatId, int $targetUserId, string $targetName, int $targetMsgId, int $actorId, array $parsed, int $issuedTs): bool
    {
        $action = $parsed['action'];
        $dur = $parsed['duration_seconds'];
        $reason = $parsed['reason'];
        $lang = $parsed['language'];

        if (($parsed['delete_target'] || $action === 'delete') && $targetMsgId > 0) {
            $this->moderation->deleteMessage($chatId, $targetMsgId, $actorId, 'ai_reply', $targetUserId, 'ai_reply');
            if ($action === 'delete') {
                return true;
            }
        }

        return match ($action) {
            'warn' => $this->moderation->warn($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $targetMsgId, $lang)['ok'],
            'unwarn' => $this->moderation->unwarn($chatId, $targetUserId, $actorId),
            'mute' => $this->moderation->mute($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $dur, $issuedTs, 'all', $lang),
            'unmute' => $this->moderation->unmute($chatId, $targetUserId, $targetName, $actorId, 'ai_reply'),
            'ban' => $this->moderation->ban($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $dur, $issuedTs, $parsed['delete_target']),
            'unban' => $this->moderation->unban($chatId, $targetUserId, $targetName, $actorId, 'ai_reply'),
            'kick' => $this->moderation->kick($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason),
            'restrict_media' => $this->moderation->mute($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $dur, $issuedTs, 'media', $lang),
            'restrict_photos' => $this->moderation->mute($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $dur, $issuedTs, 'photos', $lang),
            'restrict_videos' => $this->moderation->mute($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $dur, $issuedTs, 'videos', $lang),
            'restrict_links' => $this->moderation->mute($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $dur, $issuedTs, 'links', $lang),
            'restrict_stickers' => $this->moderation->mute($chatId, $targetUserId, $targetName, $actorId, 'ai_reply', $reason, $dur, $issuedTs, 'stickers', $lang),
            default => false,
        };
    }

    private function escalateCase(int $chatId, int $targetUserId, int $msgId, string $action, string $category, float $confidence, string $excerpt, string $lang): void
    {
        $escId = $this->aiRepo->createEscalation($chatId, $targetUserId, $msgId, $action, $category, $confidence, $excerpt);
        $group = $this->groupRepo->find($chatId) ?? [];
        $destChatId = !empty($group['log_channel_id']) ? (int) $group['log_channel_id'] : (int) ($group['owner_telegram_id'] ?? 0);
        if ($destChatId === 0) {
            return;
        }

        $text = $this->translator->get('mod.escalation_title', $lang, [
            'category' => $category,
            'conf' => (int) round($confidence * 100),
            'action' => $action,
            'excerpt' => InputSanitizer::escapeHtml(mb_substr($excerpt, 0, 180, 'UTF-8')),
        ]);
        $kb = Keyboard::make()->row([
            Keyboard::btn($this->translator->get('mod.btn_approve', $lang), "esc:{$chatId}:{$escId}:ok"),
            Keyboard::btn($this->translator->get('mod.btn_dismiss', $lang), "esc:{$chatId}:{$escId}:no"),
        ]);
        $this->bot->sendMessage($destChatId, MessageFormatter::applyDirection($text, $lang), ['reply_markup' => $kb->toArray()]);
    }

    private function looksLikeModerationInstruction(string $text): bool
    {
        return (bool) preg_match(
            '/(mute|unmute|ban|unban|kick|warn|unwarn|delete|remove|stop|silence|restrict|block|ai|اكتم|اسكت|كتم|فك الكتم|احظر|حظر|فك الحظر|اطرد|طرد|حذر|تحذير|احذف|امسح|امنع|شيل|يا ai|silencia|banear|expulsa|advierte|borra|bloquea|禁言|解禁|封禁|踢出|警告|删除|阻止|заглуши|мут|размут|бан|разбан|кик|пред|удали|запрети)/iu',
            $text
        );
    }
}
