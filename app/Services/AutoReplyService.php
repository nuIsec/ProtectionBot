<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Repositories\AutoReplyRepository;
use App\Database\Repositories\SettingsRepository;
use App\Security\InputSanitizer;
use App\Telegram\BotClient;

/**
 * Multilingual Automatic Reply engine:
 *  - Detects incoming message language (ar/en/es/zh/ru)
 *  - Matches group-specific & global triggers (contains, exact, starts_with, safe regex)
 *  - Selects a random response matching the trigger/message language
 *  - Strictly prevents bot-to-bot and reply loops
 */
final class AutoReplyService
{
    public function __construct(
        private readonly AutoReplyRepository $repo,
        private readonly SettingsRepository $settingsRepo,
        private readonly BotClient $bot
    ) {}

    public static function detectLanguage(string $text, string $fallback = 'en'): string
    {
        if (preg_match('/[\x{0600}-\x{06FF}]/u', $text)) {
            return 'ar';
        }
        if (preg_match('/[\x{4E00}-\x{9FFF}]/u', $text)) {
            return 'zh';
        }
        if (preg_match('/[\x{0400}-\x{04FF}]/u', $text)) {
            return 'ru';
        }
        if (preg_match('/[áéíóúñü¿¡]|\b(hola|gracias|buenos|buenas|por favor|adiós|amigo)\b/iu', $text)) {
            return 'es';
        }
        if (preg_match('/[a-z]/i', $text)) {
            return 'en';
        }
        return $fallback;
    }

    /**
     * @param array<string, mixed> $message
     */
    public function tryReply(int $chatId, array $message, string $groupLang): bool
    {
        // Loop prevention: never reply to bots or channel auto-forwards
        if (!empty($message['from']['is_bot']) || !empty($message['sender_chat']) || !empty($message['is_automatic_forward'])) {
            return false;
        }
        if ($this->settingsRepo->getBotSetting('global_auto_replies_enabled', '1') !== '1') {
            return false;
        }

        $text = trim((string) ($message['text'] ?? ''));
        if ($text === '' || str_starts_with($text, '/') || mb_strlen($text, 'UTF-8') > 400) {
            return false;
        }

        $detectedLang = self::detectLanguage($text, $groupLang);
        $normText = InputSanitizer::normalizeForMatching($text);
        $triggers = $this->repo->getActiveTriggersForGroup($chatId);

        foreach ($triggers as $tr) {
            $trLang = $tr['language_code'] ?? null;
            if (is_string($trLang) && $trLang !== '' && $trLang !== $detectedLang) {
                continue;
            }

            $matchType = (string) ($tr['match_type'] ?? 'contains');
            $pat = (string) ($tr['normalized_trigger'] ?? '');
            if ($pat === '') {
                continue;
            }

            $matched = match ($matchType) {
                'exact' => $normText === $pat,
                'starts_with' => str_starts_with($normText, $pat),
                'regex' => InputSanitizer::isSafeRegex((string) ($tr['trigger_text'] ?? ''))
                    && (bool) @preg_match('#' . str_replace('#', '\#', (string) $tr['trigger_text']) . '#iu', $text),
                default => mb_strpos($normText, $pat, 0, 'UTF-8') !== false,
            };

            if (!$matched) {
                continue;
            }

            $responses = $this->repo->getResponses((int) $tr['id'], $detectedLang);
            if ($responses === []) {
                continue;
            }

            $pick = $responses[random_int(0, count($responses) - 1)];
            $replyText = InputSanitizer::escapeHtml((string) ($pick['response_text'] ?? ''));
            if ($replyText === '') {
                continue;
            }

            $opts = [];
            if (($tr['reply_mode'] ?? 'reply') === 'reply' && !empty($message['message_id'])) {
                $opts['reply_to_message_id'] = (int) $message['message_id'];
            }
            $this->bot->sendMessage($chatId, $replyText, $opts);
            return true;
        }

        return false;
    }
}
