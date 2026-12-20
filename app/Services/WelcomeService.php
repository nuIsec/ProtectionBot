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
 * Handles welcome and goodbye messages with variables, multilingual templates,
 * optional media, custom inline URL buttons, previous-welcome cleanup, and auto-deletion.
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
        $text = $this->renderTemplate($template, $group, $member);
        $text = MessageFormatter::applyDirection($text, $lang);
        $keyboard = $this->buildCustomButtons($cfg['buttons_json'] ?? null);

        $opts = [];
        if ($keyboard !== null) {
            $opts['reply_markup'] = $keyboard;
        }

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
        $text = $this->renderTemplate($template, $group, $member);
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
     * @param array<string, mixed> $cfg
     */
    private function pickTemplate(array $cfg, string $lang, string $fallbackKey): string
    {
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

    /**
     * @param array<string, mixed> $group
     * @param array<string, mixed> $member
     */
    private function renderTemplate(string $template, array $group, array $member): string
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
