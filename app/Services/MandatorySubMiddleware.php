<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Repositories\MandatorySubRepository;
use App\Database\Repositories\SettingsRepository;
use App\Languages\Translator;
use App\Security\Authorization;
use App\Security\InputSanitizer;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Strict Mandatory Subscription Middleware (V4):
 *  - Parses @username, http(s)://t.me/name, t.me/name, https://t.me/name/123, numeric chat IDs (-100... / -...),
 *    forwarded messages (Bot API 7+ forward_origin + legacy forward_from_chat), sender_chat, and group messages.
 *  - Explicitly detects private invite links (t.me/+CODE / joinchat/CODE) and returns actionable instructions
 *    instead of falsely mangling them into @+CODE.
 *  - Calls getChat + getChatMember with bot's user ID and reports exact admin status & missing permissions.
 *  - Always exempts Super Admins.
 */
final class MandatorySubMiddleware
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly MandatorySubRepository $repo,
        private readonly SettingsRepository $settingsRepo,
        private readonly Authorization $auth,
        private readonly Translator $translator,
        private readonly int $botUserId
    ) {}

    public function isGloballyEnabled(): bool
    {
        return $this->settingsRepo->getBotSetting('mandatory_sub_enabled', '0') === '1';
    }

    /**
     * Pure parser for text channel/group identifiers.
     *
     * @return array{ok: bool, kind: string, target: int|string|null, reason: string}
     */
    public static function parseIdentifierInput(string $input): array
    {
        $clean = trim($input);
        if ($clean === '') {
            return ['ok' => false, 'kind' => 'empty', 'target' => null, 'reason' => 'empty'];
        }

        // Convert Arabic-Indic / Persian digits so numeric chat IDs pasted with Arabic digits still work
        $clean = strtr($clean, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        // 1. Numeric Telegram chat ID (-100... supergroup/channel or -... legacy group)
        if (preg_match('/^-100\d{5,20}$/', $clean) || preg_match('/^-\d{5,20}$/', $clean)) {
            return ['ok' => true, 'kind' => 'chat_id', 'target' => (int) $clean, 'reason' => 'ok'];
        }

        // 2. Private invite links: t.me/+CODE or t.me/joinchat/CODE (Bot API cannot resolve chat_id from invite link)
        if (preg_match('#^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/(?:\+|joinchat/)[A-Za-z0-9_-]{5,}$#i', $clean)) {
            return ['ok' => false, 'kind' => 'private_invite_link', 'target' => null, 'reason' => 'private_invite_link'];
        }

        // 3. Public Telegram URL with optional message ID (/123) and/or query params
        if (preg_match('#^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/s/([A-Za-z][A-Za-z0-9_]{3,63})(?:/\d+)?(?:\?.*)?$#i', $clean, $m)) {
            return ['ok' => true, 'kind' => 'public_link', 'target' => '@' . $m[1], 'reason' => 'ok'];
        }
        if (preg_match('#^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/([A-Za-z][A-Za-z0-9_]{3,63})(?:/\d+)?(?:\?.*)?$#i', $clean, $m)) {
            $slug = strtolower($m[1]);
            if (in_array($slug, ['joinchat', 'share', 'addstickers', 'addemoji', 'proxy', 'socks', 'c', 'bot', 'iv'], true)) {
                return ['ok' => false, 'kind' => 'private_invite_link', 'target' => null, 'reason' => 'private_invite_link'];
            }
            return ['ok' => true, 'kind' => 'public_link', 'target' => '@' . $m[1], 'reason' => 'ok'];
        }

        // 4. Private post link https://t.me/c/1234567890/42 -> resolves to -1001234567890!
        if (preg_match('#^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/c/(\d{5,20})(?:/\d+)?(?:\?.*)?$#i', $clean, $m)) {
            return ['ok' => true, 'kind' => 'private_post_link', 'target' => (int) ('-100' . $m[1]), 'reason' => 'ok'];
        }

        // 5. @username or bare username
        if (preg_match('/^@([A-Za-z][A-Za-z0-9_]{3,63})$/', $clean, $m)) {
            return ['ok' => true, 'kind' => 'username', 'target' => '@' . $m[1], 'reason' => 'ok'];
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,63}$/', $clean)) {
            return ['ok' => true, 'kind' => 'username', 'target' => '@' . $clean, 'reason' => 'ok'];
        }

        return ['ok' => false, 'kind' => 'invalid', 'target' => null, 'reason' => 'invalid_format'];
    }

    /**
     * Resolves a Telegram channel/group from any supported Telegram message payload:
     * forwarded message (Bot API 7+ forward_origin or legacy forward_from_chat), sender_chat,
     * group chat context, or text identifier (@username / URL / chat ID).
     *
     * @param array<string, mixed> $message
     * @return array{ok: bool, reason: string, input_kind: string, is_admin: bool, can_restrict: bool, missing_perms: list<string>, chat_id: int|null, chat_type: string, title: string, username: string|null, url: string, api_error: string}
     */
    public function resolveAndVerifyFromMessage(array $message, string $expectedType = 'channel'): array
    {
        $target = null;
        $kind = 'unknown';

        // 1. Bot API 7.0+ forward_origin (channel or hidden/group chat)
        if (isset($message['forward_origin']) && is_array($message['forward_origin'])) {
            $origin = $message['forward_origin'];
            $oType = (string) ($origin['type'] ?? '');
            if ($oType === 'channel' && isset($origin['chat']['id'])) {
                $target = (int) $origin['chat']['id'];
                $kind = 'forward_origin_channel';
            } elseif ($oType === 'chat' && isset($origin['sender_chat']['id'])) {
                $target = (int) $origin['sender_chat']['id'];
                $kind = 'forward_origin_chat';
            } elseif ($oType === 'user' || $oType === 'hidden_user') {
                return $this->failResult('forwarded_from_user', 'forward_origin_' . $oType);
            }
        }

        // 2. Legacy forward_from_chat
        if ($target === null && isset($message['forward_from_chat']['id'])) {
            $target = (int) $message['forward_from_chat']['id'];
            $kind = 'forward_from_chat';
        }

        // 3. Message sent inside a group/supergroup (e.g. /subadd)
        if ($target === null && isset($message['chat']['id']) && (int) $message['chat']['id'] < 0) {
            $target = (int) $message['chat']['id'];
            $kind = 'current_group';
        }

        // 4. Text or caption identifier
        if ($target === null) {
            $rawText = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
            $parsed = self::parseIdentifierInput($rawText);
            $kind = $parsed['kind'];
            if (!$parsed['ok'] || $parsed['target'] === null) {
                return $this->failResult($parsed['reason'], $kind);
            }
            $target = $parsed['target'];
        }

        return $this->verifyTarget($target, $kind, $expectedType);
    }

    /**
     * Checks Telegram Bot API to confirm whether this bot is an administrator/creator in the target chat.
     *
     * @return array{ok: bool, reason: string, input_kind: string, is_admin: bool, can_restrict: bool, missing_perms: list<string>, chat_id: int|null, chat_type: string, title: string, username: string|null, url: string, api_error: string}
     */
    public function verifyBotIsAdmin(string|int $chatIdentifier): array
    {
        if (is_int($chatIdentifier)) {
            return $this->verifyTarget($chatIdentifier, 'chat_id', '');
        }
        $parsed = self::parseIdentifierInput($chatIdentifier);
        if (!$parsed['ok'] || $parsed['target'] === null) {
            return $this->failResult($parsed['reason'], $parsed['kind']);
        }
        return $this->verifyTarget($parsed['target'], $parsed['kind'], '');
    }

    /**
     * @return array{ok: bool, reason: string, input_kind: string, is_admin: bool, can_restrict: bool, missing_perms: list<string>, chat_id: int|null, chat_type: string, title: string, username: string|null, url: string, api_error: string}
     */
    private function verifyTarget(int|string $target, string $kind, string $expectedType): array
    {
        $chatRes = $this->bot->call('getChat', ['chat_id' => $target]);
        if (($chatRes['ok'] ?? false) !== true || !is_array($chatRes['result'] ?? null)) {
            $desc = (string) ($chatRes['description'] ?? 'Chat not found or bot cannot access it');
            return $this->failResult('chat_not_accessible', $kind, $desc);
        }

        $chat = $chatRes['result'];
        $chatId = (int) ($chat['id'] ?? 0);
        $chatType = (string) ($chat['type'] ?? '');
        $title = (string) ($chat['title'] ?? (string) $target);
        $username = isset($chat['username']) && is_string($chat['username']) && $chat['username'] !== ''
            ? $chat['username']
            : null;

        if ($chatId === 0 || !in_array($chatType, ['channel', 'group', 'supergroup'], true)) {
            return $this->failResult('not_channel_or_group', $kind, "Unsupported chat type: {$chatType}");
        }

        // Build best safe URL (public username link, existing invite_link, or try exportChatInviteLink only if bot is admin)
        $url = $username !== null
            ? "https://t.me/{$username}"
            : (string) ($chat['invite_link'] ?? '');

        $isAdmin = false;
        $canRestrict = false;
        $missingPerms = [];
        $apiErr = '';

        if ($this->botUserId > 0) {
            $memRes = $this->bot->getChatMember($chatId, $this->botUserId);
            if (($memRes['ok'] ?? false) !== true) {
                $apiErr = (string) ($memRes['description'] ?? 'Unable to check bot membership');
            } else {
                $mem = is_array($memRes['result'] ?? null) ? $memRes['result'] : [];
                $status = (string) ($mem['status'] ?? '');
                $isAdmin = in_array($status, ['administrator', 'creator'], true);

                if ($status === 'creator') {
                    $canRestrict = true;
                } elseif ($status === 'administrator') {
                    $canRestrict = true;
                    // Channels require can_post_messages or admin status to verify subscribers (getChatMember works for any admin)
                    if ($url === '' && !empty($mem['can_invite_users'])) {
                        $exp = $this->bot->call('exportChatInviteLink', ['chat_id' => $chatId]);
                        if (($exp['ok'] ?? false) === true && is_string($exp['result'] ?? null)) {
                            $url = $exp['result'];
                        }
                    }
                    if ($url === '' && empty($mem['can_invite_users'])) {
                        $missingPerms[] = 'can_invite_users';
                    }
                } else {
                    $missingPerms[] = 'administrator';
                }
            }
        } else {
            $missingPerms[] = 'bot_user_id_unavailable';
        }

        // Fallback URL for private groups/channels where invite link isn't directly exposed
        if ($url === '' && $chatType !== 'private' && str_starts_with((string) $chatId, '-100')) {
            $shortId = substr((string) $chatId, 4);
            $url = "https://t.me/c/{$shortId}";
        }

        return [
            'ok' => true,
            'reason' => $isAdmin ? 'ok' : 'bot_not_admin',
            'input_kind' => $kind,
            'is_admin' => $isAdmin,
            'can_restrict' => $canRestrict,
            'missing_perms' => $missingPerms,
            'chat_id' => $chatId,
            'chat_type' => $chatType === 'channel' ? 'channel' : 'group',
            'title' => $title,
            'username' => $username,
            'url' => $url,
            'api_error' => $apiErr,
        ];
    }

    /**
     * @return array{ok: bool, reason: string, input_kind: string, is_admin: bool, can_restrict: bool, missing_perms: list<string>, chat_id: int|null, chat_type: string, title: string, username: string|null, url: string, api_error: string}
     */
    private function failResult(string $reason, string $kind, string $apiError = ''): array
    {
        return [
            'ok' => false,
            'reason' => $reason,
            'input_kind' => $kind,
            'is_admin' => false,
            'can_restrict' => false,
            'missing_perms' => [],
            'chat_id' => null,
            'chat_type' => '',
            'title' => '',
            'username' => null,
            'url' => '',
            'api_error' => $apiError,
        ];
    }

    /**
     * Returns list of active sources the user has NOT yet joined.
     * Website links are returned alongside missing Telegram chats when user still has missing joins.
     *
     * @return list<array<string, mixed>>
     */
    public function getMissingSources(int $userId): array
    {
        if (!$this->isGloballyEnabled() || $this->auth->isSuperAdmin($userId)) {
            return [];
        }

        $active = $this->repo->listActive();
        if ($active === []) {
            return [];
        }

        $missing = [];
        $websites = [];
        foreach ($active as $src) {
            $type = (string) ($src['source_type'] ?? 'channel');
            if ($type === 'website') {
                $websites[] = $src;
                continue;
            }
            $target = $src['chat_id'] !== null && (int) $src['chat_id'] !== 0
                ? (int) $src['chat_id']
                : (!empty($src['username']) ? '@' . ltrim((string) $src['username'], '@') : null);
            if ($target === null) {
                continue;
            }
            $res = $this->bot->call('getChatMember', ['chat_id' => $target, 'user_id' => $userId]);
            $status = (string) ($res['result']['status'] ?? '');
            $joined = ($res['ok'] ?? false) === true && in_array($status, ['creator', 'administrator', 'member', 'restricted'], true);
            if (!$joined) {
                $missing[] = $src;
            }
        }

        if ($missing !== [] && $websites !== []) {
            return array_merge($missing, $websites);
        }
        return $missing;
    }

    /**
     * Enforces mandatory subscription on private user interaction.
     * Returns true if the user is allowed to proceed, false if blocked (and prompt was sent).
     */
    public function enforcePrivate(int $userId, int $chatId, string $lang, ?int $messageId = null): bool
    {
        $missing = $this->getMissingSources($userId);
        if ($missing === []) {
            return true;
        }

        $customJson = $this->settingsRepo->getBotSetting('mandatory_sub_message_json', '{}') ?? '{}';
        $customMap = json_decode($customJson, true);
        $customText = (is_array($customMap) && !empty($customMap[$lang]) && is_string($customMap[$lang]))
            ? InputSanitizer::escapeHtml($customMap[$lang])
            : $this->translator->get('ms.prompt_join', $lang);

        $kb = Keyboard::make();
        foreach ($missing as $src) {
            $title = mb_substr((string) ($src['title'] ?? 'Join'), 0, 34, 'UTF-8');
            $url = (string) ($src['url'] ?? '');
            if (InputSanitizer::isSafeHttpUrl($url)) {
                $icon = match ((string) ($src['source_type'] ?? 'channel')) {
                    'group' => '👥',
                    'website' => '🌐',
                    default => '📢',
                };
                $kb->row([Keyboard::url("{$icon} {$title}", $url)]);
            }
        }
        $kb->row([Keyboard::btn($this->translator->get('ms.btn_verify', $lang), 'ms:verify')]);

        $text = MessageFormatter::applyDirection($customText, $lang);
        $opts = ['reply_markup' => $kb->toArray()];

        if ($messageId !== null && $messageId > 0) {
            $res = $this->bot->editMessageText($chatId, $messageId, $text, $opts);
            if (($res['ok'] ?? false) === true) {
                return false;
            }
        }
        $this->bot->sendMessage($chatId, $text, $opts);
        return false;
    }
}
