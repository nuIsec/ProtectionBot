<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;
use App\Languages\Translator;
use App\Security\InputSanitizer;

/**
 * DB-backed Development / Updates Channel button configuration (never hardcoded).
 */
final class DevChannelRepository
{
    public function __construct(private readonly Connection $db) {}

    /** @return array<string, mixed> */
    public function get(): array
    {
        return $this->db->fetchOne('SELECT * FROM `dev_channel_settings` WHERE `id` = 1') ?? [
            'id' => 1,
            'is_enabled' => 0,
            'channel_username' => null,
            'channel_url' => null,
            'labels_json' => null,
            'show_on_start' => 1,
            'show_on_help' => 1,
        ];
    }

    public function setChannel(?string $username, ?string $url, int $updatedBy): bool
    {
        $cleanUrl = $url !== null ? trim($url) : '';
        $cleanUser = $username !== null ? ltrim(substr(trim($username), 0, 99), '@') : '';

        if ($cleanUrl === '' && $cleanUser !== '') {
            $cleanUrl = "https://t.me/{$cleanUser}";
        }
        if ($cleanUrl !== '' && !InputSanitizer::isSafeHttpUrl($cleanUrl)) {
            return false;
        }

        $this->db->execute(
            'UPDATE `dev_channel_settings`
             SET `channel_username` = :u, `channel_url` = :url, `updated_by` = :by
             WHERE `id` = 1',
            [':u' => $cleanUser !== '' ? $cleanUser : null, ':url' => $cleanUrl !== '' ? $cleanUrl : null, ':by' => $updatedBy]
        );
        return true;
    }

    public function removeChannel(int $updatedBy): void
    {
        $this->db->execute(
            'UPDATE `dev_channel_settings`
             SET `is_enabled` = 0, `channel_username` = NULL, `channel_url` = NULL, `updated_by` = :by
             WHERE `id` = 1',
            [':by' => $updatedBy]
        );
    }

    public function toggleFlag(string $flag, int $updatedBy): bool
    {
        if (!in_array($flag, ['is_enabled', 'show_on_start', 'show_on_help'], true)) {
            return false;
        }
        $row = $this->get();
        $next = ((int) ($row[$flag] ?? 0)) === 1 ? 0 : 1;
        $this->db->execute(
            "UPDATE `dev_channel_settings` SET `{$flag}` = :val, `updated_by` = :by WHERE `id` = 1",
            [':val' => $next, ':by' => $updatedBy]
        );
        return $next === 1;
    }

    public function setLabel(string $lang, ?string $label, int $updatedBy): void
    {
        $row = $this->get();
        $labels = $this->decodeLabels(is_string($row['labels_json'] ?? null) ? $row['labels_json'] : null);
        $clean = $label !== null ? InputSanitizer::cleanText($label, 64) : '';
        if ($clean === '') {
            unset($labels[$lang]);
        } else {
            $labels[$lang] = $clean;
        }
        $json = $labels === [] ? null : json_encode($labels, JSON_UNESCAPED_UNICODE);
        $this->db->execute(
            'UPDATE `dev_channel_settings` SET `labels_json` = :j, `updated_by` = :by WHERE `id` = 1',
            [':j' => $json, ':by' => $updatedBy]
        );
    }

    /**
     * Returns ready-to-render button array ['label' => ..., 'url' => ...] or null if disabled/unconfigured.
     *
     * @return array{label: string, url: string}|null
     */
    public function getButtonFor(string $placement, string $lang, Translator $translator): ?array
    {
        $row = $this->get();
        if ((int) ($row['is_enabled'] ?? 0) !== 1) {
            return null;
        }
        if ($placement === 'start' && (int) ($row['show_on_start'] ?? 1) !== 1) {
            return null;
        }
        if ($placement === 'help' && (int) ($row['show_on_help'] ?? 1) !== 1) {
            return null;
        }
        $url = trim((string) ($row['channel_url'] ?? ''));
        if (!InputSanitizer::isSafeHttpUrl($url)) {
            return null;
        }
        $labels = $this->decodeLabels(is_string($row['labels_json'] ?? null) ? $row['labels_json'] : null);
        $label = $labels[$lang] ?? $labels['ar'] ?? $labels['en'] ?? $translator->get('dc.default_label', $lang);
        return ['label' => $label, 'url' => $url];
    }

    /** @return array<string, string> */
    public function decodeLabels(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && is_string($v) && trim($v) !== '') {
                $out[$k] = trim($v);
            }
        }
        return $out;
    }
}
