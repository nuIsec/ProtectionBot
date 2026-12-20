<?php

declare(strict_types=1);

namespace App\Protection\Advanced;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Moderation\ModerationService;
use App\Security\InputSanitizer;
use App\Telegram\BotClient;

/**
 * Advanced Protection Suite:
 *  - Account restrictions (require username, RTL override spoofs, suspicious names, group impersonation)
 *  - Forwarded-message restrictions (users, channels, bots, all)
 *  - Mention-spam & excessive tagging protection
 *  - Service-message cleanup (join, leave, pin, title/photo)
 *  - Custom keyword & regex auto-moderation rules
 */
final class AdvancedProtection
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationService $moderation
    ) {}

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluateServiceCleanup(int $chatId, array $message, array $settings): bool
    {
        if ((int) ($settings['service_cleanup_enabled'] ?? 0) !== 1) {
            return false;
        }
        $msgId = (int) ($message['message_id'] ?? 0);
        if ($msgId <= 0) {
            return false;
        }

        $shouldDelete = false;
        if ((int) ($settings['service_delete_join'] ?? 1) === 1 && isset($message['new_chat_members'])) {
            $shouldDelete = true;
        }
        if ((int) ($settings['service_delete_leave'] ?? 1) === 1 && isset($message['left_chat_member'])) {
            $shouldDelete = true;
        }
        if ((int) ($settings['service_delete_pin'] ?? 0) === 1 && isset($message['pinned_message'])) {
            $shouldDelete = true;
        }
        if ((int) ($settings['service_delete_title_photo'] ?? 0) === 1 && (
            isset($message['new_chat_title']) || isset($message['new_chat_photo']) || isset($message['delete_chat_photo'])
        )) {
            $shouldDelete = true;
        }

        if ($shouldDelete) {
            $this->bot->deleteMessage($chatId, $msgId);
            return true;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluateAccount(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['account_enabled'] ?? 0) !== 1) {
            return false;
        }
        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        $msgId = (int) ($message['message_id'] ?? 0);
        $first = (string) ($user['first_name'] ?? '');
        $last = (string) ($user['last_name'] ?? '');
        $fullName = trim("{$first} {$last}");
        $username = (string) ($user['username'] ?? '');

        $reason = null;

        if ((int) ($settings['account_require_username'] ?? 0) === 1 && $username === '') {
            $reason = 'missing_username';
        } elseif ((int) ($settings['account_block_rtl_override'] ?? 1) === 1 && preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $fullName)) {
            $reason = 'rtl_override_spoof';
        } elseif ((int) ($settings['account_block_suspicious_names'] ?? 1) === 1 && preg_match('#https?://|t\.me/|bit\.ly/#i', $fullName)) {
            $reason = 'suspicious_account_name';
        } elseif ((int) ($settings['account_block_impersonation'] ?? 0) === 1) {
            $group = $this->groupRepo->find($chatId);
            $groupTitle = mb_strtolower(trim((string) ($group['title'] ?? '')), 'UTF-8');
            if ($groupTitle !== '' && mb_strtolower($fullName, 'UTF-8') === $groupTitle) {
                $reason = 'group_impersonation';
            }
        }

        if ($reason === null) {
            return false;
        }

        $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'account');
        $action = (string) ($settings['account_action'] ?? 'warn');
        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, $fullName, null, 'protection', $reason, $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, $fullName, null, 'protection', $reason, 1800, time(), 'all', $lang),
            'kick' => $this->moderation->kick($chatId, $userId, $fullName, null, 'protection', $reason),
            default => null,
        };
        return true;
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluateForward(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['forward_enabled'] ?? 0) !== 1) {
            return false;
        }

        $origin = $message['forward_origin'] ?? null;
        $isForward = is_array($origin) || isset($message['forward_from']) || isset($message['forward_from_chat']);
        if (!$isForward) {
            return false;
        }

        $blocked = false;
        if ((int) ($settings['forward_block_all'] ?? 0) === 1) {
            $blocked = true;
        } elseif (is_array($origin)) {
            $type = (string) ($origin['type'] ?? '');
            if ($type === 'channel' && (int) ($settings['forward_block_channels'] ?? 1) === 1) {
                $blocked = true;
            } elseif ($type === 'user' && !empty($origin['sender_user']['is_bot']) && (int) ($settings['forward_block_bots'] ?? 1) === 1) {
                $blocked = true;
            } elseif ($type === 'user' && (int) ($settings['forward_block_users'] ?? 0) === 1) {
                $blocked = true;
            }
        } else {
            if (isset($message['forward_from_chat']) && (int) ($settings['forward_block_channels'] ?? 1) === 1) {
                $blocked = true;
            } elseif (!empty($message['forward_from']['is_bot']) && (int) ($settings['forward_block_bots'] ?? 1) === 1) {
                $blocked = true;
            } elseif (isset($message['forward_from']) && (int) ($settings['forward_block_users'] ?? 0) === 1) {
                $blocked = true;
            }
        }

        if (!$blocked) {
            return false;
        }

        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        $msgId = (int) ($message['message_id'] ?? 0);
        $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'forward');
        $action = (string) ($settings['forward_action'] ?? 'delete');
        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, (string) ($user['first_name'] ?? ''), null, 'protection', 'forbidden_forward', $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, (string) ($user['first_name'] ?? ''), null, 'protection', 'forbidden_forward', 900, time(), 'all', $lang),
            default => null,
        };
        return true;
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluateMentions(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['mention_enabled'] ?? 0) !== 1) {
            return false;
        }
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        if ($text === '') {
            return false;
        }
        $entities = array_merge(
            is_array($message['entities'] ?? null) ? $message['entities'] : [],
            is_array($message['caption_entities'] ?? null) ? $message['caption_entities'] : []
        );
        $mentionCount = 0;
        foreach ($entities as $ent) {
            if (is_array($ent) && in_array($ent['type'] ?? '', ['mention', 'text_mention'], true)) {
                $mentionCount++;
            }
        }
        $max = max(2, (int) ($settings['mention_max_per_message'] ?? 5));
        $massTag = (int) ($settings['mention_block_mass_tag'] ?? 1) === 1 && preg_match('/\b@(all|everyone|here|admins)\b/i', $text);

        if ($mentionCount <= $max && !$massTag) {
            return false;
        }

        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        $msgId = (int) ($message['message_id'] ?? 0);
        $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'mentions');
        $action = (string) ($settings['mention_action'] ?? 'warn');
        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, (string) ($user['first_name'] ?? ''), null, 'protection', 'mention_spam', $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, (string) ($user['first_name'] ?? ''), null, 'protection', 'mention_spam', 1800, time(), 'all', $lang),
            default => null,
        };
        return true;
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluateCustomRules(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['custom_rules_enabled'] ?? 1) !== 1) {
            return false;
        }
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        if ($text === '') {
            return false;
        }
        $rules = $this->settingsRepo->getCustomRules($chatId, true);
        if ($rules === []) {
            return false;
        }

        $lowerText = mb_strtolower($text, 'UTF-8');
        foreach ($rules as $rule) {
            $pattern = (string) ($rule['pattern'] ?? '');
            $lowerPat = mb_strtolower($pattern, 'UTF-8');
            $matched = match ((string) ($rule['match_type'] ?? 'contains')) {
                'exact' => $lowerText === $lowerPat,
                'starts_with' => str_starts_with($lowerText, $lowerPat),
                'ends_with' => str_ends_with($lowerText, $lowerPat),
                'regex' => InputSanitizer::isSafeRegex($pattern) && (bool) @preg_match('#' . str_replace('#', '\#', $pattern) . '#iu', $text),
                default => $lowerPat !== '' && mb_strpos($lowerText, $lowerPat, 0, 'UTF-8') !== false,
            };

            if (!$matched) {
                continue;
            }

            $user = $message['from'] ?? [];
            $userId = (int) ($user['id'] ?? 0);
            $userName = (string) ($user['first_name'] ?? '');
            $msgId = (int) ($message['message_id'] ?? 0);
            $action = (string) ($rule['action'] ?? 'delete');
            $durSec = max(0, (int) ($rule['action_duration_minutes'] ?? 0)) * 60;
            $ruleName = (string) ($rule['rule_name'] ?? 'custom_rule');

            if ($action === 'reply') {
                if (!empty($rule['response_text'])) {
                    $this->bot->sendMessage($chatId, InputSanitizer::escapeHtml((string) $rule['response_text']), ['reply_to_message_id' => $msgId]);
                }
                return true;
            }

            $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'custom_rule');
            match ($action) {
                'warn' => $this->moderation->warn($chatId, $userId, $userName, null, 'protection', $ruleName, $msgId, $lang),
                'mute' => $this->moderation->mute($chatId, $userId, $userName, null, 'protection', $ruleName, $durSec > 0 ? $durSec : 1800, time(), 'all', $lang),
                'kick' => $this->moderation->kick($chatId, $userId, $userName, null, 'protection', $ruleName),
                'ban' => $this->moderation->ban($chatId, $userId, $userName, null, 'protection', $ruleName, $durSec),
                default => null,
            };
            return true;
        }
        return false;
    }
}
