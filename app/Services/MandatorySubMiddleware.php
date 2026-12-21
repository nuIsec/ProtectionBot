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
 * Strict Mandatory Subscription Middleware:
 *  - Verifies the bot is actually an administrator in a channel/group BEFORE allowing activation.
 *  - Blocks private commands/callbacks/AI assistant until user joins all active channel/group sources.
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
     * Checks Telegram Bot API to confirm whether this bot is an administrator/creator in the target chat.
     *
     * @return array{ok: bool, is_admin: bool, chat_id: int|null, title: string, username: string|null, url: string}
     */
    public function verifyBotIsAdmin(string $chatIdentifier): array
    {
        $clean = trim($chatIdentifier);
        if (str_starts_with($clean, 'https://t.me/')) {
            $clean = '@' . ltrim(substr($clean, strlen('https://t.me/')), '/');
        } elseif (!str_starts_with($clean, '-100') && !str_starts_with($clean, '@')) {
            $clean = '@' . ltrim($clean, '@');
        }

        $chatRes = $this->bot->call('getChat', ['chat_id' => $clean]);
        if (($chatRes['ok'] ?? false) !== true || !is_array($chatRes['result'] ?? null)) {
            return ['ok' => false, 'is_admin' => false, 'chat_id' => null, 'title' => '', 'username' => null, 'url' => ''];
        }

        $chat = $chatRes['result'];
        $chatId = (int) ($chat['id'] ?? 0);
        $title = (string) ($chat['title'] ?? $clean);
        $username = isset($chat['username']) ? (string) $chat['username'] : null;
        $url = $username !== null && $username !== ''
            ? "https://t.me/{$username}"
            : (string) ($chat['invite_link'] ?? '');

        if ($this->botUserId <= 0 || $chatId === 0) {
            return ['ok' => true, 'is_admin' => false, 'chat_id' => $chatId ?: null, 'title' => $title, 'username' => $username, 'url' => $url];
        }

        $memRes = $this->bot->getChatMember($chatId, $this->botUserId);
        $status = (string) ($memRes['result']['status'] ?? '');
        $isAdmin = ($memRes['ok'] ?? false) === true && in_array($status, ['administrator', 'creator'], true);

        return [
            'ok' => true,
            'is_admin' => $isAdmin,
            'chat_id' => $chatId,
            'title' => $title,
            'username' => $username,
            'url' => $url,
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
            $title = mb_substr((string) ($src['title'] ?? 'Join'), 0, 36, 'UTF-8');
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
