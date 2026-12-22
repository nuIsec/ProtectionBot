<?php

declare(strict_types=1);

namespace App\Moderation;

/**
 * Multilingual temporary duration parser (supports 1m, 5m, 10m, 30m, 1h, 2h, 6h, 12h, 24h, custom)
 * across Arabic, English, Spanish, Chinese, and Russian.
 */
final class DurationParser
{
    /** Preset durations offered in Telegram inline keyboards (in minutes) */
    public const PRESETS_MINUTES = [1, 5, 10, 30, 60, 120, 360, 720, 1440];

    /**
     * Parses a natural-language or shorthand duration expression into seconds.
     * Returns 0 if permanent/unspecified.
     */
    public static function parseToSeconds(string $text): int
    {
        $s = mb_strtolower(trim($text), 'UTF-8');
        if ($s === '') {
            return 0;
        }

        // Convert Arabic-Indic & Persian digits to ASCII digits
        $s = strtr($s, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        // Exact common word phrases
        $wordPhrases = [
            // Arabic
            'ربع ساعة' => 900, 'ربع ساعه' => 900,
            'ثلث ساعة' => 1200, 'ثلث ساعه' => 1200,
            'نصف ساعة' => 1800, 'نص ساعة' => 1800, 'نص ساعه' => 1800,
            'ساعة ونصف' => 5400, 'ساعة ونص' => 5400,
            'ساعتين ونصف' => 9000, 'ساعتين ونص' => 9000,
            'دقيقة' => 60, 'دقيقه' => 60, 'دقيقتين' => 120, 'دقيقتان' => 120,
            'ثلاث دقائق' => 180, 'خمس دقائق' => 300, 'عشر دقائق' => 600, 'خمسة عشر دقيقة' => 900, 'ثلاثين دقيقة' => 1800,
            'ساعة' => 3600, 'ساعه' => 3600, 'ساعتين' => 7200, 'ساعتان' => 7200,
            'ثلاث ساعات' => 10800, 'اربع ساعات' => 14400, 'أربع ساعات' => 14400,
            'خمس ساعات' => 18000, 'ست ساعات' => 21600, 'ثمان ساعات' => 28800, 'عشر ساعات' => 36000, 'اثنا عشر ساعة' => 43200,
            'نصف يوم' => 43200, 'نص يوم' => 43200,
            'يوم' => 86400, 'يومين' => 172800, 'يومان' => 172800,
            'ثلاث ايام' => 259200, 'ثلاثة أيام' => 259200, 'ثلاثة ايام' => 259200,
            'اسبوع' => 604800, 'أسبوع' => 604800, 'اسبوعين' => 1209600, 'أسبوعين' => 1209600,
            // English
            'quarter hour' => 900, 'half an hour' => 1800, 'half hour' => 1800,
            'one hour and a half' => 5400, 'an hour and a half' => 5400,
            'two hours' => 7200, 'three hours' => 10800, 'four hours' => 14400,
            'five hours' => 18000, 'six hours' => 21600, 'twelve hours' => 43200,
            'an hour' => 3600, 'one hour' => 3600,
            'two minutes' => 120, 'three minutes' => 180, 'five minutes' => 300,
            'ten minutes' => 600, 'fifteen minutes' => 900, 'thirty minutes' => 1800,
            'a minute' => 60, 'one minute' => 60,
            'one day' => 86400, 'a day' => 86400, 'two days' => 172800, 'three days' => 259200,
            'one week' => 604800, 'a week' => 604800, 'two weeks' => 1209600,
            // Spanish
            'media hora' => 1800, 'una hora' => 3600, 'dos horas' => 7200, 'tres horas' => 10800,
            'un minuto' => 60, 'un día' => 86400, 'un dia' => 86400, 'una semana' => 604800,
            // Chinese
            '半小时' => 1800, '一小时' => 3600, '两小时' => 7200, '三小时' => 10800,
            '一分钟' => 60, '一天' => 86400, '一周' => 604800,
            // Russian
            'полчаса' => 1800, 'два часа' => 7200, 'три часа' => 10800, 'час' => 3600,
            'минуту' => 60, 'день' => 86400, 'сутки' => 86400, 'неделю' => 604800,
        ];

        // Numeric + unit match (handles "بعد 3 ساعات", "لمدة 2h", "30m", "5 دقائق", "10 minutos", "6小时", "15 минут")
        if (preg_match('/(\d+)\s*(s|sec|secs|second|seconds|ثانية|ثانيه|ثوانٍ|ثواني|seg|segundos|秒|сек|секунд\w*|m|min|mins|minute|minutes|دقيقة|دقيقه|دقائق|minutos?|分钟|分|мин|минут\w*|h|hr|hrs|hour|hours|ساعة|ساعه|ساعات|horas?|小时|时|ч|час\w*|d|day|days|يوم|أيام|ايام|días?|dias?|天|日|д|дн\w*|день|суток|w|week|weeks|أسبوع|اسبوع|أسابيع|semanas?|周|недел\w*)/iu', $s, $m)) {
            $value = (int) $m[1];
            $unit = mb_strtolower($m[2], 'UTF-8');
            $mult = self::unitMultiplier($unit);
            return max(0, min($value * $mult, 365 * 86400));
        }

        // Fallback to exact phrase scan (prefer longer phrases first)
        uksort($wordPhrases, static fn(string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
        foreach ($wordPhrases as $phrase => $seconds) {
            if (mb_strpos($s, $phrase, 0, 'UTF-8') !== false) {
                return $seconds;
            }
        }

        return 0;
    }

    private static function unitMultiplier(string $unit): int
    {
        return match (true) {
            str_starts_with($unit, 's') || str_starts_with($unit, 'ث') || str_starts_with($unit, '秒') || str_starts_with($unit, 'с') => 1,
            str_starts_with($unit, 'w') || str_contains($unit, 'سبوع') || str_contains($unit, 'سابيع') || str_starts_with($unit, 'sem') || $unit === '周' || str_starts_with($unit, 'нед') => 604800,
            str_starts_with($unit, 'd') || str_starts_with($unit, 'ي') || str_starts_with($unit, 'أ') || str_starts_with($unit, 'ا') || str_contains($unit, 'ía') || $unit === '天' || $unit === '日' || str_starts_with($unit, 'д') => 86400,
            str_starts_with($unit, 'h') || str_starts_with($unit, 'س') || str_contains($unit, '时') || str_starts_with($unit, 'ч') => 3600,
            default => 60,
        };
    }

    public static function clampMinutes(int $minutes): int
    {
        return max(0, min($minutes, 525600)); // Up to 1 year
    }
}
