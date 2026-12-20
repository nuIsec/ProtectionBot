<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Security\InputSanitizer;

/**
 * Formats messages safely for Telegram HTML mode with RTL support for Arabic.
 */
final class MessageFormatter
{
    public static function userMention(int $userId, string $name): string
    {
        $safeName = InputSanitizer::escapeHtml($name !== '' ? $name : (string) $userId);
        return "<a href=\"tg://user?id={$userId}\">{$safeName}</a>";
    }

    public static function toggleIcon(bool $enabled): string
    {
        return $enabled ? '✅' : '⛔';
    }

    public static function isRtl(string $lang): bool
    {
        return $lang === 'ar';
    }

    /**
     * Wrap message with Right-To-Left Mark when rendering Arabic so mixed tokens/numbers align cleanly.
     */
    public static function applyDirection(string $text, string $lang): string
    {
        if (!self::isRtl($lang)) {
            return $text;
        }
        return "\u{200F}" . $text;
    }

    /**
     * Interpolate welcome/goodbye template variables safely.
     *
     * @param array<string, string|int> $vars
     */
    public static function template(string $template, array $vars): string
    {
        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{' . $key . '}'] = (string) $value;
        }
        return strtr($template, $replacements);
    }

    public static function formatDuration(int $seconds, string $lang): string
    {
        if ($seconds <= 0) {
            return match ($lang) {
                'ar' => 'دائم',
                'es' => 'Permanente',
                'zh' => '永久',
                'ru' => 'Навсегда',
                default => 'Permanent',
            };
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        $parts = [];
        if ($days > 0) {
            $parts[] = "{$days}" . match ($lang) {
                'ar' => ' يوم',
                'es' => 'd',
                'zh' => '天',
                'ru' => 'д',
                default => 'd',
            };
        }
        if ($hours > 0) {
            $parts[] = "{$hours}" . match ($lang) {
                'ar' => ' ساعة',
                'es' => 'h',
                'zh' => '小时',
                'ru' => 'ч',
                default => 'h',
            };
        }
        if ($minutes > 0) {
            $parts[] = "{$minutes}" . match ($lang) {
                'ar' => ' دقيقة',
                'es' => 'm',
                'zh' => '分钟',
                'ru' => 'м',
                default => 'm',
            };
        }
        if ($parts === [] && $secs > 0) {
            $parts[] = "{$secs}" . match ($lang) {
                'ar' => ' ثانية',
                'es' => 's',
                'zh' => '秒',
                'ru' => 'с',
                default => 's',
            };
        }

        return implode(' ', $parts);
    }
}
