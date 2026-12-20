<?php

declare(strict_types=1);

namespace App\Languages;

use App\Database\Connection;

/**
 * Multilingual translation engine supporting Arabic (default), English, Spanish, Chinese (Simplified), and Russian.
 * Loads organized files from /languages/{code}.php with optional runtime DB overrides.
 */
final class Translator
{
    public const SUPPORTED = ['ar', 'en', 'es', 'zh', 'ru'];

    public const LABELS = [
        'ar' => '🇸🇦 العربية',
        'en' => '🇬🇧 English',
        'es' => '🇪🇸 Español',
        'zh' => '🇨🇳 中文',
        'ru' => '🇷🇺 Русский',
    ];

    /** @var array<string, array<string, string>> */
    private array $cache = [];

    public function __construct(
        private readonly string $langDir,
        private readonly string $defaultLang = 'ar',
        private readonly ?Connection $db = null
    ) {}

    public function normalizeLang(?string $code): string
    {
        $c = strtolower(trim((string) $code));
        if (str_contains($c, '-')) {
            $c = explode('-', $c, 2)[0];
        }
        return in_array($c, self::SUPPORTED, true) ? $c : $this->defaultLang;
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public function get(string $key, ?string $lang = null, array $params = []): string
    {
        $code = $this->normalizeLang($lang);
        $messages = $this->load($code);

        $text = $messages[$key] ?? null;
        if ($text === null && $code !== $this->defaultLang) {
            $text = $this->load($this->defaultLang)[$key] ?? null;
        }
        if ($text === null && $code !== 'en') {
            $text = $this->load('en')[$key] ?? null;
        }
        if ($text === null) {
            return $key;
        }

        if ($params !== []) {
            $replace = [];
            foreach ($params as $pKey => $pVal) {
                $replace[':' . $pKey] = (string) $pVal;
                $replace['{' . $pKey . '}'] = (string) $pVal;
            }
            $text = strtr($text, $replace);
        }

        return $text;
    }

    /**
     * @return array<string, string>
     */
    public function load(string $code): array
    {
        $code = $this->normalizeLang($code);
        if (isset($this->cache[$code])) {
            return $this->cache[$code];
        }

        $file = rtrim($this->langDir, '/\\') . "/{$code}.php";
        $data = is_file($file) ? require $file : [];
        if (!is_array($data)) {
            $data = [];
        }

        // Apply optional DB translation overrides
        if ($this->db instanceof Connection) {
            try {
                $rows = $this->db->fetchAll(
                    'SELECT `trans_key`, `trans_value` FROM `translations` WHERE `language_code` = :lang',
                    [':lang' => $code]
                );
                foreach ($rows as $row) {
                    $data[(string) $row['trans_key']] = (string) $row['trans_value'];
                }
            } catch (\Throwable) {
                // Keep file translations if DB table isn't ready yet
            }
        }

        $this->cache[$code] = $data;
        return $data;
    }
}
