<?php

declare(strict_types=1);

namespace App\AI;

use App\Database\Repositories\AiRepository;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\SettingsRepository;
use App\Languages\Translator;
use App\Moderation\DurationParser;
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

        $targetUser = $reply['from'] ?? [];
        $targetUserId = (int) ($targetUser['id'] ?? 0);
        $targetName = trim((string) ($targetUser['first_name'] ?? ''));
        $targetMsgId = (int) ($reply['message_id'] ?? 0);
        $adminMsgId = (int) ($message['message_id'] ?? 0);

        $groupLang = $this->translator->normalizeLang((string) ($aiSettings['response_language'] ?? $this->groupRepo->getLanguage($chatId)));
        $assignment = $this->aiRepo->getGroupAssignment($chatId);

        $parsed = null;
        $providerSlug = 'fallback';
        $modelId = null;
        $latencyMs = 0;

        if ($assignment !== null) {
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

            $providerSlug = $res['provider'];
            $modelId = $res['model'];
            $latencyMs = $res['latency_ms'];

            if ($res['ok']) {
                $parsed = $this->parser->parseAdminCommand($res['content'], $text, $groupLang);
            } else {
                $this->aiRepo->logModerationDecision(
                    $chatId, 'admin_reply', $res['provider'], $res['model'], $actorId, $targetUserId,
                    $targetMsgId, null, null, null, null, 'error', $res['error'], $res['latency_ms']
                );
            }
        }

        // Deterministic fallback if AI wasn't assigned, failed, or missed a clear moderation phrase
        if ($parsed === null || ($parsed['action'] === 'none' && empty($parsed['needs_clarification']))) {
            $fallback = $this->fallbackAdminCommandParser($text, $groupLang);
            if ($fallback !== null) {
                $parsed = $fallback;
            }
        }

        if ($parsed === null) {
            return false;
        }

        // Ask for clarification when intent exists but target/duration is ambiguous
        if (!empty($parsed['needs_clarification']) && !empty($parsed['clarification_question'])) {
            $this->bot->sendMessage(
                $chatId,
                MessageFormatter::applyDirection('🤔 ' . InputSanitizer::escapeHtml((string) $parsed['clarification_question']), $parsed['language']),
                ['reply_to_message_id' => $adminMsgId]
            );
            return true;
        }

        if ($parsed['action'] === 'none' || $parsed['confidence'] < 0.6) {
            return false;
        }

        // Mandatory deterministic validation
        $check = $this->validator->validateAdminRequestedAction($chatId, $actorId, $targetUserId, $parsed['action'], $aiSettings);
        if (!$check['allowed']) {
            $this->aiRepo->logModerationDecision(
                $chatId, 'admin_reply', $providerSlug, $modelId, $actorId, $targetUserId,
                $targetMsgId, $parsed['action'], null, $parsed['confidence'], null, 'rejected_auth', $check['reason'], $latencyMs
            );
            return true;
        }

        // Load group settings BEFORE executing so delete_target_on_ai_command is respected independently of admin message deletion
        $groupSettings = $this->settingsRepo->getGroupSettings($chatId);
        $deleteTargetDefault = (int) ($groupSettings['delete_target_on_ai_command'] ?? 1) === 1;
        $deleteAdminCmd = (int) ($groupSettings['delete_admin_ai_command'] ?? 1) === 1;

        // Strictly separate original target message ID from moderator command message ID
        $safeTargetMsgId = ($targetMsgId > 0 && $targetMsgId !== $adminMsgId) ? $targetMsgId : 0;

        // Execute approved moderation action using the EXACT issue timestamp from the admin message!
        $executed = $this->executeAdminAction(
            $chatId, $targetUserId, $targetName, $safeTargetMsgId, $actorId, $parsed, $issuedTimestamp, $deleteTargetDefault
        );

        // Delete moderator command message independently when enabled
        if ($executed && $deleteAdminCmd && $adminMsgId > 0 && $adminMsgId !== $safeTargetMsgId) {
            $this->bot->deleteMessage($chatId, $adminMsgId);
        }

        $this->aiRepo->logModerationDecision(
            $chatId, 'admin_reply', $providerSlug, $modelId, $actorId, $targetUserId,
            $safeTargetMsgId, $parsed['action'], $executed ? $parsed['action'] : null,
            $parsed['confidence'], null, $executed ? 'executed' : 'rejected_policy', $parsed['reason'], $latencyMs
        );

        $confirmLang = $parsed['language'];
        if ($executed) {
            // Always use varied, natural, emoji-rich confirmation preserving exact action & duration
            $confirm = MessageFormatter::variedModConfirmation($parsed['action'], $parsed['duration_seconds'], $confirmLang);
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
        if ($text === '' || mb_strlen($text, 'UTF-8') < 2) {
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
    private function executeAdminAction(
        int $chatId,
        int $targetUserId,
        string $targetName,
        int $targetMsgId,
        int $actorId,
        array $parsed,
        int $issuedTs,
        bool $deleteTargetDefault = true
    ): bool {
        $action = $parsed['action'];
        $dur = $parsed['duration_seconds'];
        $reason = $parsed['reason'];
        $lang = $parsed['language'];

        $punitiveAction = in_array($action, ['mute', 'ban', 'kick', 'warn'], true) || str_starts_with($action, 'restrict_');
        $shouldDeleteTarget = $action === 'delete' || $parsed['delete_target'] || ($punitiveAction && $deleteTargetDefault);

        if ($shouldDeleteTarget && $targetMsgId > 0) {
            $deleted = $this->moderation->deleteMessage($chatId, $targetMsgId, $actorId, 'ai_reply', $targetUserId, 'ai_reply');
            if ($action === 'delete') {
                return $deleted;
            }
        } elseif ($action === 'delete') {
            return false;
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

    /**
     * Public pure helper so automated tests can verify multilingual natural-language command parsing.
     *
     * @return array{action: string, duration_seconds: int, delete_target: bool, reason: string, language: string, confirmation: string, confidence: float, needs_clarification: bool, clarification_question: string}|null
     */
    public static function parseAdminCommandText(string $text, string $fallbackLang = 'ar'): ?array
    {
        $l = mb_strtolower(trim($text), 'UTF-8');
        $lang = $fallbackLang;
        if (preg_match('/[\x{0600}-\x{06FF}]/u', $text)) {
            $lang = 'ar';
        } elseif (preg_match('/[\x{0400}-\x{04FF}]/u', $text)) {
            $lang = 'ru';
        } elseif (preg_match('/[\x{4E00}-\x{9FFF}]/u', $text)) {
            $lang = 'zh';
        } elseif (preg_match('/(silencia|banear|expulsa|advierte|borra|quita)/iu', $l)) {
            $lang = 'es';
        } elseif (preg_match('/\b(mute|unmute|ban|unban|kick|remove|warn|unwarn|delete|timeout|silence)\b/i', $l)) {
            $lang = 'en';
        }

        $dur = DurationParser::parseToSeconds($text);
        $deleteTarget = (bool) preg_match('/(delete|remove\s+(?:the\s+)?msg|remove\s+message|spam|احذف|احذفه|احذفها|امسح|امسحه|امسحها|حذف|حذفه|مسح\s+رسالته|borra|删除|удали)/iu', $l);

        $action = match (true) {
            (bool) preg_match('/(unmute|فك\s+الكتم|الغاء\s+الكتم|إلغاء\s+الكتم|ارفع\s+الكتم|desmutear|quitar\s+silencio|解禁|解除禁言|размут|снять\s+мут)/iu', $l)
                && !preg_match('/(بعد|after|then|ثم|luego|后|через)/iu', $l) => 'unmute',
            (bool) preg_match('/(unban|فك\s+الحظر|الغاء\s+الحظر|إلغاء\s+الحظر|desbanear|解封|разбан)/iu', $l) => 'unban',
            (bool) preg_match('/(unwarn|مسح\s+التحذير|احذف\s+التحذير|فك\s+التحذير|quitar\s+advertencia|撤销警告|снять\s+варн)/iu', $l) => 'unwarn',
            (bool) preg_match('/(mute|timeout|silence|كتم|مكتوم|مكتومه|اكتم|اكتمه|اكتمها|اسكت|اسكته|قيد|قيده|تقييد|silencia|mutear|禁言|заглуши|мут|замуть)/iu', $l) => 'mute',
            (bool) preg_match('/(ban\b|banear|حظر|احظر|احظره|احظرها|باند|封禁|забань|бан\b)/iu', $l) => 'ban',
            (bool) preg_match('/(kick|remove\s+(this|him|her|user|member)|get\s+(him|her)\s+out|throw\s+(him|her)\s+out|طرد|اطرد|اطرده|اطردها|طلعه|طلعها|برا\s+الجروب|برا\s+المجموعة|اخرجه|أخرجه|شيل|شيله|ازالة|إزالة|expulsa|踢出|кик|выгони)/iu', $l) => 'kick',
            (bool) preg_match('/(warn|warning|تحذير|حذر|حذره|حذرها|انذار|إنذار|انذره|أنذره|advierte|警告|варн|пред\b|предупреди)/iu', $l) => 'warn',
            (bool) preg_match('/(delete\s*(this|it|message|his|her)?|remove\s+(this|it|message)|احذف\s*(هذه|الرسالة|رسالته|ها)?|امسح\s*(هذه|الرسالة|رسالته|ها)?|حذفه|مسح\s+رسالته|borra|删除|удали)/iu', $l) => 'delete',
            default => 'none',
        };

        if ($action === 'none') {
            return null;
        }

        return [
            'action' => $action,
            'duration_seconds' => in_array($action, ['mute', 'ban'], true) ? $dur : 0,
            'delete_target' => $deleteTarget || $action === 'delete',
            'reason' => 'admin_ai_command',
            'language' => $lang,
            'confirmation' => '',
            'confidence' => 0.85,
            'needs_clarification' => false,
            'clarification_question' => '',
        ];
    }

    /**
     * @return array{action: string, duration_seconds: int, delete_target: bool, reason: string, language: string, confirmation: string, confidence: float, needs_clarification: bool, clarification_question: string}|null
     */
    private function fallbackAdminCommandParser(string $text, string $fallbackLang): ?array
    {
        return self::parseAdminCommandText($text, $fallbackLang);
    }
}
