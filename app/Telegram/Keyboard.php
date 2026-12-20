<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Security\InputSanitizer;

/**
 * Clean native Telegram InlineKeyboardMarkup builder.
 * Uses only native Telegram inline buttons (no unsupported HTML/CSS transparency hacks).
 */
final class Keyboard
{
    /** @var list<list<array<string, string>>> */
    private array $rows = [];

    public static function make(): self
    {
        return new self();
    }

    /**
     * @param list<array<string, string>> $buttons
     */
    public function row(array $buttons): self
    {
        $filtered = array_values(array_filter($buttons, static fn(array $b): bool => ($b['text'] ?? '') !== ''));
        if ($filtered !== []) {
            $this->rows[] = $filtered;
        }
        return $this;
    }

    /** @return array<string, string> */
    public static function btn(string $text, string $callbackData): array
    {
        // Guard Telegram's hard 64-byte callback_data limit
        if (strlen($callbackData) > 64) {
            $callbackData = substr($callbackData, 0, 64);
        }
        return [
            'text' => $text,
            'callback_data' => $callbackData,
        ];
    }

    /** @return array<string, string> */
    public static function url(string $text, string $url): array
    {
        if (!InputSanitizer::isSafeHttpUrl($url)) {
            return ['text' => $text, 'callback_data' => 'noop'];
        }
        return [
            'text' => $text,
            'url' => $url,
        ];
    }

    public function back(string $label, string $callbackData): self
    {
        return $this->row([self::btn($label, $callbackData)]);
    }

    /**
     * Add compact pagination bar.
     */
    public function pagination(int $page, int $totalPages, string $prefix, string $prevLabel = '◀️', string $nextLabel = '▶️'): self
    {
        if ($totalPages <= 1) {
            return $this;
        }
        $row = [];
        if ($page > 1) {
            $row[] = self::btn($prevLabel, "{$prefix}:" . ($page - 1));
        }
        $row[] = self::btn("{$page}/{$totalPages}", 'noop');
        if ($page < $totalPages) {
            $row[] = self::btn($nextLabel, "{$prefix}:" . ($page + 1));
        }
        return $this->row($row);
    }

    /**
     * @return array{inline_keyboard: list<list<array<string, string>>>}
     */
    public function toArray(): array
    {
        return ['inline_keyboard' => $this->rows];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
