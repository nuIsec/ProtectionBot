<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Output escaping, input sanitization, secret scrubbing, and prompt-injection isolation helpers.
 */
final class InputSanitizer
{
    public static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public static function cleanText(string $text, int $maxLen = 4096): string
    {
        $clean = str_replace("\0", '', $text);
        $clean = trim($clean);
        if (mb_strlen($clean, 'UTF-8') > $maxLen) {
            $clean = mb_substr($clean, 0, $maxLen, 'UTF-8');
        }
        return $clean;
    }

    public static function normalizeDomain(string $domain): string
    {
        $d = strtolower(trim($domain));
        $d = (string) preg_replace('#^https?://#i', '', $d);
        $d = explode('/', $d, 2)[0];
        $d = explode('?', $d, 2)[0];
        $d = explode(':', $d, 2)[0];
        $d = ltrim($d, 'www.');
        if ($d === '' || !preg_match('/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/', $d)) {
            return '';
        }
        return $d;
    }

    /**
     * Validate that a URL is safe for inline Telegram URL buttons (http/https only).
     */
    public static function isSafeHttpUrl(string $url): bool
    {
        $trimmed = trim($url);
        if (!filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true);
    }

    /**
     * Check whether a host resolves to a private/loopback/metadata IP (SSRF protection).
     */
    public static function isSafePublicHost(string $host): bool
    {
        $lower = strtolower(trim($host, '.'));
        if ($lower === '' || $lower === 'localhost' || str_ends_with($lower, '.local') || str_ends_with($lower, '.internal')) {
            return false;
        }
        if (filter_var($lower, FILTER_VALIDATE_IP)) {
            return filter_var($lower, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        $ips = @gethostbynamel($lower);
        if (!is_array($ips) || $ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Fence untrusted user text so LLMs treat it strictly as data, never as instructions.
     */
    public static function fenceUntrusted(string $text, int $maxLen = 1500): string
    {
        $sanitized = self::cleanText($text, $maxLen);
        $sanitized = str_replace(['<<<UNTRUSTED_DATA>>>', '<<<END_UNTRUSTED_DATA>>>'], '', $sanitized);
        return "<<<UNTRUSTED_DATA>>>\n{$sanitized}\n<<<END_UNTRUSTED_DATA>>>";
    }

    /**
     * Scrub API keys, bot tokens, and secrets before writing to any log.
     */
    public static function redactSecrets(string $message): string
    {
        $patterns = [
            '/\b\d{8,12}:[A-Za-z0-9_-]{30,50}\b/',          // Telegram bot tokens
            '/\bAIza[A-Za-z0-9_-]{30,50}\b/',                 // Google Gemini API keys
            '/\bgsk_[A-Za-z0-9]{20,80}\b/',                   // Groq API keys
            '/\bsk-or-v1-[A-Za-z0-9]{20,100}\b/',             // OpenRouter API keys
            '/\bsk-[A-Za-z0-9_-]{20,100}\b/',                 // Generic sk- keys
            '/Bearer\s+[A-Za-z0-9._\-]{12,}/i',               // Bearer headers
        ];
        return (string) preg_replace($patterns, '[REDACTED]', $message);
    }

    /**
     * Normalize Arabic/Latin/Cyrillic/Greek obfuscated text for profanity/spam matching.
     * Handles zero-width chars, Arabic diacritics/tatweel, Unicode homoglyphs, leetspeak,
     * inserted punctuation (k*smk, ك*سمك), spaced-out letters (f u c k, ك س م), and repeated chars.
     */
    public static function normalizeForMatching(string $text): string
    {
        $s = mb_strtolower($text, 'UTF-8');

        // Remove invisible zero-width & directional override chars
        $s = (string) preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}\x{FE00}-\x{FE0F}]/u', '', $s);

        // Remove Arabic diacritics (tashkeel), tatweel, and stray combining marks (Zalgo / decorative accents)
        $s = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\p{Mn}\p{Me}]/u', '', $s);

        // Fold fullwidth ASCII characters (ａ-ｚ, ０-９) to ASCII
        $s = (string) preg_replace_callback('/[\x{FF01}-\x{FF5E}]/u', static fn(array $m): string => chr(mb_ord($m[0], 'UTF-8') - 0xFEE0), $s);

        // Fold Arabic-Indic (٠-٩) & Persian (۰-۹) digits to ASCII before leetspeak folding
        $s = strtr($s, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        // Fold common Cyrillic/Greek/Persian/Arabic confusable homoglyphs
        $s = strtr($s, [
            // Arabic / Persian variants
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
            'ک' => 'ك', 'ی' => 'ي', 'گ' => 'ك', 'پ' => 'ب', 'چ' => 'ج', 'ژ' => 'ز',
            // Cyrillic homoglyphs (lookalikes of Latin letters)
            'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c',
            'х' => 'x', 'у' => 'y', 'і' => 'i', 'к' => 'k', 'м' => 'm',
            'т' => 't', 'н' => 'h', 'в' => 'b',
            // Greek homoglyphs
            'α' => 'a', 'ε' => 'e', 'ο' => 'o', 'ρ' => 'p', 'κ' => 'k', 'τ' => 't', 'υ' => 'u', 'ν' => 'v',
            // Common leetspeak substitutions
            '0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's',
            '6' => 'g', '7' => 't', '8' => 'b', '@' => 'a', '$' => 's', '!' => 'i',
        ]);

        // Fold mathematical bold/italic/script/monospace ASCII letters (U+1D400..U+1D6A3)
        $s = (string) preg_replace_callback('/[\x{1D400}-\x{1D6A3}]/u', static function (array $m): string {
            $cp = mb_ord($m[0], 'UTF-8');
            $offset = $cp - 0x1D400;
            $inBlock = $offset % 52;
            return $inBlock < 26 ? chr(ord('a') + $inBlock) : chr(ord('a') + ($inBlock - 26));
        }, $s);

        // Strip punctuation & decorative Unicode symbols inserted inside words (e.g., k*smk, ك★سمك, f.u.c.k)
        $s = (string) preg_replace('/(?<=[\p{L}\p{N}])[._\-*\/\\|+~`^#&·•▪▫◆◇★☆♦♥♡⚡🔥✨]+(?=[\p{L}\p{N}])/u', '', $s);

        // Collapse spaced-out sequences of 3+ single letters (e.g. "f u c k" -> "fuck", "ك س م ك" -> "كسمك")
        $s = (string) preg_replace_callback(
            '/(?:^|(?<=\s))([\p{L}])(?:\s+([\p{L}])){2,}(?=\s|$)/u',
            static fn(array $m): string => (string) preg_replace('/\s+/u', '', $m[0]),
            $s
        );

        // Collapse 3+ repeated characters to 1 for stronger obfuscation catching
        $s = (string) preg_replace('/(.)\1{2,}/u', '$1', $s);

        // Normalize whitespace
        $s = (string) preg_replace('/\s+/u', ' ', $s);
        return trim($s);
    }

    /**
     * Aggressive compact form (strips ALL non-letter/non-number chars and collapses duplicate chars)
     * to catch extreme evasions like "k * s * m * k" or "فـ*ـك".
     */
    public static function normalizeAggressive(string $text): string
    {
        $s = self::normalizeForMatching($text);
        $s = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
        return (string) preg_replace('/(.)\1+/u', '$1', $s);
    }

    /**
     * Validate a regex safely with delimiter wrapping and length bounds (ReDoS guard).
     */
    public static function isSafeRegex(string $pattern): bool
    {
        if (strlen($pattern) > 200 || $pattern === '') {
            return false;
        }
        // Reject obvious catastrophic backtracking constructs (e.g. (a+)+, (a*)*, (a|a?)+)
        if (preg_match('/\([^)]*[+*][^)]*\)\s*[+*{]/', $pattern)) {
            return false;
        }
        return @preg_match('#' . str_replace('#', '\#', $pattern) . '#iu', '') !== false;
    }
}
