<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\SettingsRepository;
use App\Languages\Translator;
use App\Security\InputSanitizer;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Handles welcome and goodbye messages with:
 *  - Variables ({first_name}, {name}, {mention}, {username}, {id}, {group}, {title}, {count})
 *  - Multilingual templates (templates_json) & multiple random variations (variations_json)
 *  - Optional media including photo, video, animation, document, and sticker
 *  - Custom inline URL buttons, previous-welcome cleanup, auto-deletion, and admin preview
 */
final class WelcomeService
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationRepository $modRepo,
        private readonly Translator $translator
    ) {}

    /**
     * @param array<string, mixed> $member
     */
    public function sendWelcome(int $chatId, array $member): void
    {
        $cfg = $this->settingsRepo->getWelcome($chatId);
        if ((int) ($cfg['is_enabled'] ?? 0) !== 1) {
            return;
        }

        $group = $this->groupRepo->find($chatId) ?? [];
        $lang = $this->translator->normalizeLang((string) ($group['language_code'] ?? 'ar'));

        // Delete previous welcome message if cleanup is enabled
        if ((int) ($cfg['delete_previous'] ?? 1) === 1 && !empty($cfg['last_welcome_message_id'])) {
            $this->bot->deleteMessage($chatId, (int) $cfg['last_welcome_message_id']);
        }

        $template = $this->pickTemplate($cfg, $lang, 'welcome.default_message');
        $text = self::renderTemplateString($template, $group, $member);
        $text = MessageFormatter::applyDirection($text, $lang);
        $keyboard = $this->buildCustomButtons($cfg['buttons_json'] ?? null);
        $opts = $keyboard !== null ? ['reply_markup' => $keyboard] : [];

        $res = $this->sendWithOptionalMedia($chatId, $text, (string) ($cfg['media_type'] ?? 'none'), (string) ($cfg['media_file_id'] ?? ''), $opts);
        if (($res['ok'] ?? false) === true && isset($res['result']['message_id'])) {
            $msgId = (int) $res['result']['message_id'];
            $this->settingsRepo->updateWelcome($chatId, ['last_welcome_message_id' => $msgId]);

            $autoDel = (int) ($cfg['auto_delete_seconds'] ?? 0);
            if ($autoDel > 0) {
                $this->modRepo->scheduleTask('delete_message', $chatId, null, ['message_id' => $msgId], gmdate('Y-m-d H:i:s', time() + $autoDel));
            }
        }
    }

    /**
     * @param array<string, mixed> $member
     */
    public function sendGoodbye(int $chatId, array $member): void
    {
        $cfg = $this->settingsRepo->getGoodbye($chatId);
        if ((int) ($cfg['is_enabled'] ?? 0) !== 1) {
            return;
        }

        $group = $this->groupRepo->find($chatId) ?? [];
        $lang = $this->translator->normalizeLang((string) ($group['language_code'] ?? 'ar'));

        $template = $this->pickTemplate($cfg, $lang, 'goodbye.default_message');
        $text = self::renderTemplateString($template, $group, $member);
        $text = MessageFormatter::applyDirection($text, $lang);
        $keyboard = $this->buildCustomButtons($cfg['buttons_json'] ?? null);
        $opts = $keyboard !== null ? ['reply_markup' => $keyboard] : [];

        $res = $this->sendWithOptionalMedia($chatId, $text, (string) ($cfg['media_type'] ?? 'none'), (string) ($cfg['media_file_id'] ?? ''), $opts);
        if (($res['ok'] ?? false) === true && isset($res['result']['message_id'])) {
            $autoDel = (int) ($cfg['auto_delete_seconds'] ?? 60);
            if ($autoDel > 0) {
                $this->modRepo->scheduleTask('delete_message', $chatId, null, ['message_id' => (int) $res['result']['message_id']], gmdate('Y-m-d H:i:s', time() + $autoDel));
            }
        }
    }

    /**
     * Sends a live preview of the group's welcome or goodbye message to an admin's private chat.
     */
    public function previewToPrivate(int $groupId, int $adminChatId, string $kind, array $sampleMember): void
    {
        $isGoodbye = $kind === 'goodbye';
        $cfg = $isGoodbye ? $this->settingsRepo->getGoodbye($groupId) : $this->settingsRepo->getWelcome($groupId);
        $group = $this->groupRepo->find($groupId) ?? ['title' => (string) $groupId, 'member_count' => 128];
        $lang = $this->translator->normalizeLang((string) ($group['language_code'] ?? 'ar'));

        $fallbackKey = $isGoodbye ? 'goodbye.default_message' : 'welcome.default_message';
        $template = $this->pickTemplate($cfg, $lang, $fallbackKey);
        $text = MessageFormatter::applyDirection(self::renderTemplateString($template, $group, $sampleMember), $lang);
        $keyboard = $this->buildCustomButtons($cfg['buttons_json'] ?? null);
        $opts = $keyboard !== null ? ['reply_markup' => $keyboard] : [];

        $this->sendWithOptionalMedia($adminChatId, $text, (string) ($cfg['media_type'] ?? 'none'), (string) ($cfg['media_file_id'] ?? ''), $opts);
    }

    /**
     * Decodes stored variations_json as a clean list of non-empty template strings.
     *
     * @return list<string>
     */
    public static function decodeVariations(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }
        return $out;
    }

    /**
     * Pure helper for rendering placeholders safely (HTML-escaped).
     *
     * @param array<string, mixed> $group
     * @param array<string, mixed> $member
     */
    public static function renderTemplateString(string $template, array $group, array $member): string
    {
        $userId = (int) ($member['id'] ?? 0);
        $firstName = trim((string) ($member['first_name'] ?? ''));
        $lastName = trim((string) ($member['last_name'] ?? ''));
        $fullName = trim("{$firstName} {$lastName}");
        $username = !empty($member['username']) ? '@' . (string) $member['username'] : $fullName;
        $groupTitle = InputSanitizer::escapeHtml((string) ($group['title'] ?? ''));
        $count = (int) ($group['member_count'] ?? 0);

        return MessageFormatter::template($template, [
            'mention' => MessageFormatter::userMention($userId, $fullName),
            'name' => InputSanitizer::escapeHtml($fullName),
            'first_name' => InputSanitizer::escapeHtml($firstName),
            'username' => InputSanitizer::escapeHtml($username),
            'id' => $userId,
            'group' => $groupTitle,
            'title' => $groupTitle,
            'count' => $count,
        ]);
    }

    /**
     * Picks a random variation if variations_json is populated; otherwise language-specific template,
     * then single message_template, then default localized translation.
     *
     * @param array<string, mixed> $cfg
     */
    private function pickTemplate(array $cfg, string $lang, string $fallbackKey): string
    {
        $variations = self::decodeVariations(is_string($cfg['variations_json'] ?? null) ? $cfg['variations_json'] : null);
        if ($variations !== []) {
            return $variations[random_int(0, count($variations) - 1)];
        }
        if (!empty($cfg['templates_json'])) {
            $templates = json_decode((string) $cfg['templates_json'], true);
            if (is_array($templates) && !empty($templates[$lang])) {
                return (string) $templates[$lang];
            }
        }
        if (!empty($cfg['message_template'])) {
            return (string) $cfg['message_template'];
        }
        return $this->translator->get($fallbackKey, $lang);
    }

    /** @return array<string, mixed>|null */
    private function buildCustomButtons(?string $buttonsJson): ?array
    {
        if ($buttonsJson === null || trim($buttonsJson) === '') {
            return null;
        }
        $rows = json_decode($buttonsJson, true);
        if (!is_array($rows) || $rows === []) {
            return null;
        }
        $kb = Keyboard::make();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $btns = [];
            foreach ($row as $item) {
                if (isset($item['text'], $item['url']) && InputSanitizer::isSafeHttpUrl((string) $item['url'])) {
                    $btns[] = Keyboard::url((string) $item['text'], (string) $item['url']);
                }
            }
            if ($btns !== []) {
                $kb->row($btns);
            }
        }
        $arr = $kb->toArray();
        return $arr['inline_keyboard'] !== [] ? $arr : null;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function sendWithOptionalMedia(int $chatId, string $text, string $mediaType, string $fileId, array $options): array
    {
        if ($fileId !== '' && $mediaType !== 'none') {
            if ($mediaType === 'sticker') {
                $this->bot->sendSticker($chatId, $fileId);
                return $this->bot->sendMessage($chatId, $text, $options);
            }
            return match ($mediaType) {
                'photo' => $this->bot->sendPhoto($chatId, $fileId, $text, $options),
                'video' => $this->bot->sendVideo($chatId, $fileId, $text, $options),
                'animation' => $this->bot->sendAnimation($chatId, $fileId, $text, $options),
                'document' => $this->bot->sendDocument($chatId, $fileId, $text, $options),
                default => $this->bot->sendMessage($chatId, $text, $options),
            };
        }
        return $this->bot->sendMessage($chatId, $text, $options);
    }
}
