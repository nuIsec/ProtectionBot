<?php

declare(strict_types=1);

namespace App\Handlers;

use App\AI\ModerationEngine;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\UserRepository;
use App\Logging\Logger;
use App\Protection\ProtectionManager;
use App\Services\AutoReplyService;
use App\Telegram\BotClient;

/**
 * Handles ALL group & supergroup updates.
 *
 * CRITICAL NON-NEGOTIABLE RULE:
 *  - NEVER respond to /start or display admin/welcome/info panels inside groups.
 *  - NEVER respond to unknown slash commands inside groups.
 *  - Delete recognized bot command messages in groups when permitted and configured.
 *  - Keep full moderation, protection modules, CAPTCHA checks, and AI moderation active.
 */
final class GroupHandler
{
    private const RECOGNIZED_COMMANDS = [
        'start', 'help', 'settings', 'admin', 'panel', 'menu', 'config', 'ai', 'lang',
        'language', 'rules', 'stats', 'captcha', 'antispam', 'antiflood', 'antiraid',
    ];

    public function __construct(
        private readonly BotClient $bot,
        private readonly GroupRepository $groupRepo,
        private readonly UserRepository $userRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly ProtectionManager $protections,
        private readonly ModerationEngine $aiModeration,
        private readonly Logger $logger,
        private readonly ?AutoReplyService $autoReply = null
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
        if (is_array($from) && !empty($from['id'])) {
            $this->userRepo->upsertFromTelegram($from);
        }

        $msgId = (int) ($message['message_id'] ?? 0);
        $text = trim((string) ($message['text'] ?? ''));

        // STRICT COMMAND SUPPRESSION IN GROUPS
        if ($text !== '' && str_starts_with($text, '/')) {
            if (preg_match('#^/([a-zA-Z0-9_]+)(?:@\w+)?(?:\s|$)#', $text, $m)) {
                $cmd = strtolower($m[1]);
                $gs = $this->settingsRepo->getGroupSettings($chatId);
                if (in_array($cmd, self::RECOGNIZED_COMMANDS, true) && (int) ($gs['delete_group_commands'] ?? 1) === 1 && $msgId > 0) {
                    $this->bot->deleteMessage($chatId, $msgId);
                }
            }
            // ALWAYS return silently — never send /start panels, info, menus, or unknown-command replies in groups!
            return;
        }

        $lang = $this->groupRepo->getLanguage($chatId);
        $this->logger->logMessageEvent($chatId, isset($from['id']) ? (int) $from['id'] : null, $msgId, $this->detectType($message), 'processed', null);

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
        if ($globalAi) {
            $this->aiModeration->evaluateAutonomous($chatId, $message);
        }

        // 4. Multilingual automatic replies (with bot/loop guard)
        $this->autoReply?->tryReply($chatId, $message, $lang);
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
