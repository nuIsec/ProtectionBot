<?php

declare(strict_types=1);

namespace App\Handlers;

use App\AI\ModerationEngine;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\MandatorySubRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\UserRepository;
use App\Languages\Translator;
use App\Logging\Logger;
use App\Protection\ProtectionManager;
use App\Security\Authorization;
use App\Security\InputSanitizer;
use App\Services\AutoReplyService;
use App\Services\MandatorySubMiddleware;
use App\Services\SocialInteractionService;
use App\Telegram\BotClient;
use App\Telegram\MessageFormatter;

/**
 * Handles ALL group & supergroup updates.
 *
 * CRITICAL NON-NEGOTIABLE RULE:
 *  - NEVER respond to /start or display admin/welcome/info panels inside groups.
 *  - NEVER respond to unknown slash commands inside groups.
 *  - Delete recognized bot command messages in groups when permitted and configured.
 *  - Super-admin-only /subadd inside a target group registers it privately via MandatorySubMiddleware.
 *  - Keep full moderation, protection modules, CAPTCHA checks, AI moderation, auto-replies, and optional Social AI active.
 */
final class GroupHandler
{
    private const RECOGNIZED_COMMANDS = [
        'start', 'help', 'settings', 'admin', 'panel', 'menu', 'config', 'ai', 'lang',
        'language', 'rules', 'stats', 'captcha', 'antispam', 'antiflood', 'antiraid', 'subadd',
    ];

    public function __construct(
        private readonly BotClient $bot,
        private readonly GroupRepository $groupRepo,
        private readonly UserRepository $userRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly ProtectionManager $protections,
        private readonly ModerationEngine $aiModeration,
        private readonly Logger $logger,
        private readonly ?AutoReplyService $autoReply = null,
        private readonly ?SocialInteractionService $socialAi = null,
        private readonly ?MandatorySubMiddleware $msubMiddleware = null,
        private readonly ?MandatorySubRepository $msubRepo = null,
        private readonly ?Authorization $auth = null,
        private readonly ?Translator $translator = null
    ) {}

    /**
     * @param array<string, mixed> $message
     */
    public function handle(array $message): void
    {
        $chat = $message['chat'] ?? [];
        $chatId = (int) ($chat['id'] ?? 0);
        if ($chatId >= 0) {
            return;
        }

        $this->groupRepo->ensureGroup($chat);
        $from = $message['from'] ?? [];
        $actorId = is_array($from) ? (int) ($from['id'] ?? 0) : 0;
        if (is_array($from) && $actorId > 0) {
            $this->userRepo->upsertFromTelegram($from);
        }

        $msgId = (int) ($message['message_id'] ?? 0);
        $text = trim((string) ($message['text'] ?? ''));

        // STRICT COMMAND SUPPRESSION IN GROUPS (with private-only super-admin /subadd capture)
        if ($text !== '' && str_starts_with($text, '/')) {
            if (preg_match('#^/([a-zA-Z0-9_]+)(?:@\w+)?(?:\s|$)#', $text, $m)) {
                $cmd = strtolower($m[1]);
                $gs = $this->settingsRepo->getGroupSettings($chatId);

                if ($cmd === 'subadd' && $actorId > 0 && $this->auth !== null && $this->auth->isSuperAdmin($actorId)) {
                    if ($msgId > 0) {
                        $this->bot->deleteMessage($chatId, $msgId);
                    }
                    $this->handleSubAddFromGroup($message, $actorId);
                    return;
                }

                if (in_array($cmd, self::RECOGNIZED_COMMANDS, true) && (int) ($gs['delete_group_commands'] ?? 1) === 1 && $msgId > 0) {
                    $this->bot->deleteMessage($chatId, $msgId);
                }
            }
            // ALWAYS return silently — never send /start panels, info, menus, or unknown-command replies in groups!
            return;
        }

        $lang = $this->groupRepo->getLanguage($chatId);
        $this->logger->logMessageEvent($chatId, $actorId > 0 ? $actorId : null, $msgId, $this->detectType($message), 'processed', null);

        // 1. Check natural-language AI moderation instruction from an authorized admin replying to a user
        //    Pass the exact Telegram message date (issue timestamp) so expiration is calculated accurately.
        $issuedTs = isset($message['date']) && (int) $message['date'] > 0 ? (int) $message['date'] : time();
        if (isset($message['reply_to_message']) && $this->aiModeration->handleAdminReplyCommand($chatId, $message, $issuedTs)) {
            return;
        }

        // 2. Run independent modular protection center (service cleanup, CAPTCHA text, accounts, flood, forward, media, links, profanity, mentions, spam, custom rules)
        if ($this->protections->processMessage($chatId, $message, $lang)) {
            return;
        }

        // 3. Autonomous / Hybrid AI moderation (if enabled for this group)
        $globalAi = $this->settingsRepo->getBotSetting('global_ai_enabled', '1') === '1';
        if ($globalAi && $this->aiModeration->evaluateAutonomous($chatId, $message)) {
            return;
        }

        // 4. Multilingual automatic replies (with bot/loop guard)
        if ($this->autoReply !== null && $this->autoReply->tryReply($chatId, $message, $lang)) {
            return;
        }

        // 5. Controlled Social AI Interaction (only when unmoderated & no auto-reply fired)
        $this->socialAi?->tryInteract($chatId, $message, $lang);
    }

    /**
     * Registers the current group for Mandatory Subscription and notifies the super-admin PRIVATELY.
     *
     * @param array<string, mixed> $message
     */
    private function handleSubAddFromGroup(array $message, int $superAdminId): void
    {
        if ($this->msubMiddleware === null || $this->msubRepo === null || $this->translator === null) {
            return;
        }
        $lang = $this->translator->normalizeLang($this->userRepo->getLanguage($superAdminId));
        $check = $this->msubMiddleware->resolveAndVerifyFromMessage($message, 'group');
        if (!$check['ok'] || $check['chat_id'] === null || $check['url'] === '') {
            $detail = $check['api_error'] !== '' ? "\n<code>" . InputSanitizer::escapeHtml($check['api_error']) . '</code>' : '';
            $this->bot->sendMessage($superAdminId, MessageFormatter::applyDirection($this->translator->get('ms.err_unaccessible', $lang) . $detail, $lang));
            return;
        }
        $saved = $this->msubRepo->upsertSource(
            $check['chat_type'] === 'channel' ? 'channel' : 'group',
            $check['chat_id'],
            $check['username'],
            $check['title'],
            $check['url'],
            $superAdminId,
            $check['is_admin'],
            $check['is_admin']
        );
        $summary = $this->translator->get('ms.summary_card', $lang, [
            'title' => InputSanitizer::escapeHtml($check['title']),
            'username' => $check['username'] !== null ? '@' . InputSanitizer::escapeHtml($check['username']) : '-',
            'chat_id' => (string) $check['chat_id'],
            'type' => $check['chat_type'],
            'bot_admin' => $this->translator->get($check['is_admin'] ? 'common.on' : 'common.off', $lang),
            'active' => $this->translator->get($check['is_admin'] ? 'common.enabled' : 'common.disabled', $lang),
            'dup' => $saved['duplicate'] ? $this->translator->get('ms.updated_existing', $lang) : $this->translator->get('ms.added_new', $lang),
        ]);
        if (!$check['is_admin']) {
            $summary .= "\n\n" . $this->translator->get('ms.bot_not_admin', $lang);
        }
        $this->bot->sendMessage($superAdminId, MessageFormatter::applyDirection($summary, $lang));
    }

    /** @param array<string, mixed> $message */
    private function detectType(array $message): string
    {
        foreach (['photo', 'video', 'animation', 'sticker', 'document', 'audio', 'voice', 'video_note', 'contact', 'location', 'poll'] as $t) {
            if (isset($message[$t])) {
                return $t;
            }
        }
        return 'text';
    }
}
