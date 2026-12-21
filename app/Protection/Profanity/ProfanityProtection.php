<?php

declare(strict_types=1);

namespace App\Protection\Profanity;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Moderation\ModerationService;
use App\Security\InputSanitizer;

/**
 * Multilingual Profanity & Inappropriate Content filter:
 *  - Arabic, English, Spanish, Russian, and Chinese built-in baseline lists
 *  - Custom per-group banned word lists from MySQL
 *  - Common obfuscation & repeated-character normalization
 *  - Safe regex support with configurable delete/warn/mute/ban
 */
final class ProfanityProtection
{
    /** @var array<string, list<string>> */
    private const BASELINE_WORDS = [
        'ar' => ['شرموط', 'قحب', 'منيوك', 'كسامك', 'زبك', 'خول', 'عرص', 'يلعن', 'كلب ابن'],
        'en' => ['fuck', 'motherfucker', 'bitch', 'asshole', 'cunt', 'nigger', 'faggot', 'whore', 'slut'],
        'es' => ['puta', 'puto', 'mierda', 'pendejo', 'cabron', 'gilipollas', 'hijo de puta', 'maricon'],
        'ru' => ['блять', 'блядь', 'сука', 'пиздец', 'нахуй', 'хуй', 'ебать', 'пидор', 'мудак'],
        'zh' => ['操你妈', '傻逼', '草泥马', '滚蛋', '妈逼', '尼玛', '贱人'],
    ];

    public function __construct(
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationService $moderation
    ) {}

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluate(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['profanity_enabled'] ?? 0) !== 1) {
            return false;
        }

        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        if ($this->groupRepo->isExempt($chatId, $userId, 'profanity')) {
            return false;
        }

        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        if ($text === '') {
            return false;
        }

        $normalize = (int) ($settings['profanity_normalize_obfuscation'] ?? 1) === 1;
        $haystack = $normalize ? InputSanitizer::normalizeForMatching($text) : mb_strtolower($text, 'UTF-8');

        // Apply per-group/global allowed-word exceptions first to prevent false positives
        $exceptions = $this->settingsRepo->getProfanityExceptions($chatId, 200);
        foreach ($exceptions as $exc) {
            $excNorm = (string) ($exc['normalized_word'] ?? '');
            if ($excNorm !== '') {
                $haystack = str_ireplace($excNorm, ' ', $haystack);
            }
        }
        $haystack = trim((string) preg_replace('/\s+/u', ' ', $haystack));
        if ($haystack === '') {
            return false;
        }

        $compact = $normalize ? InputSanitizer::normalizeAggressive($haystack) : '';

        $matched = $this->checkBuiltInLists($haystack, $compact, $settings);
        if (!$matched) {
            $matched = $this->checkCustomWords($chatId, $haystack, $compact, $text);
        }

        if (!$matched) {
            return false;
        }

        $msgId = (int) ($message['message_id'] ?? 0);
        $userName = trim((string) ($user['first_name'] ?? ''));

        if ((int) ($settings['profanity_delete'] ?? 1) === 1) {
            $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'profanity');
        }

        $action = (string) ($settings['profanity_action'] ?? 'warn');
        $muteMinutes = max(1, (int) ($settings['profanity_mute_minutes'] ?? 60));

        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, $userName, null, 'protection', 'profanity', $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, $userName, null, 'protection', 'profanity', $muteMinutes * 60, time(), 'all', $lang),
            'ban' => $this->moderation->ban($chatId, $userId, $userName, null, 'protection', 'profanity', 0),
            default => null,
        };

        return true;
    }

    /** @param array<string, mixed> $settings */
    private function checkBuiltInLists(string $haystack, string $compact, array $settings): bool
    {
        foreach (self::BASELINE_WORDS as $code => $words) {
            if ((int) ($settings["profanity_lang_{$code}"] ?? 0) !== 1) {
                continue;
            }
            foreach ($words as $word) {
                $norm = InputSanitizer::normalizeForMatching($word);
                if ($norm !== '' && str_contains($haystack, $norm) && $this->isWordBoundaryMatch($haystack, $norm, $code)) {
                    return true;
                }
                if ($compact !== '') {
                    $aggr = InputSanitizer::normalizeAggressive($word);
                    // Only run aggressive compact matching on longer unambiguous tokens (>= 4 chars) to avoid false positives
                    if (mb_strlen($aggr, 'UTF-8') >= 4 && mb_strpos($compact, $aggr, 0, 'UTF-8') !== false) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private function checkCustomWords(int $chatId, string $haystack, string $compact, string $rawText): bool
    {
        $words = $this->settingsRepo->getBannedWords($chatId, 200);
        foreach ($words as $row) {
            if ((int) ($row['is_regex'] ?? 0) === 1) {
                $pat = (string) ($row['word'] ?? '');
                if (InputSanitizer::isSafeRegex($pat) && @preg_match('#' . str_replace('#', '\#', $pat) . '#iu', $rawText)) {
                    return true;
                }
                continue;
            }
            $norm = (string) ($row['normalized_word'] ?? '');
            if ($norm !== '' && mb_strpos($haystack, $norm, 0, 'UTF-8') !== false) {
                return true;
            }
            if ($compact !== '' && $norm !== '') {
                $aggr = InputSanitizer::normalizeAggressive($norm);
                if (mb_strlen($aggr, 'UTF-8') >= 4 && mb_strpos($compact, $aggr, 0, 'UTF-8') !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    private function isWordBoundaryMatch(string $haystack, string $needle, string $lang): bool
    {
        // Chinese does not use spaces between words
        if ($lang === 'zh') {
            return true;
        }
        $quoted = preg_quote($needle, '/');
        return (bool) preg_match('/(?:^|[\s\p{P}])' . $quoted . '(?:$|[\s\p{P}])/u', $haystack);
    }
}
