<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;
use App\Security\InputSanitizer;

/**
 * Persistent storage for the private /start welcome screen:
 *  - Global welcome image (enabled flag, current file_id, default file_id)
 *  - Per-language welcome titles, descriptions, and optional image overrides
 *  - Configurable welcome buttons (localized labels, callback/URL targets, enable/disable)
 *
 * Never modifies user or group language preferences.
 */
final class StartScreenRepository
{
    public const BUILTIN_LABEL_KEYS = [
        'groups' => 'menu.groups',
        'protection' => 'menu.protection',
        'ai' => 'menu.ai',
        'users' => 'menu.users',
        'stats' => 'menu.stats',
        'lang' => 'menu.lang',
        'bot_settings' => 'menu.bot_settings',
        'help' => 'menu.help',
    ];

    public const DEFAULT_BUTTON_ROWS = [
        ['slot_key' => 'groups', 'button_type' => 'callback', 'action_value' => 'm:groups:1', 'row_index' => 0, 'sort_order' => 0],
        ['slot_key' => 'protection', 'button_type' => 'callback', 'action_value' => 'm:prot:1', 'row_index' => 0, 'sort_order' => 1],
        ['slot_key' => 'ai', 'button_type' => 'callback', 'action_value' => 'm:ai', 'row_index' => 1, 'sort_order' => 0],
        ['slot_key' => 'users', 'button_type' => 'callback', 'action_value' => 'm:users:1', 'row_index' => 1, 'sort_order' => 1],
        ['slot_key' => 'stats', 'button_type' => 'callback', 'action_value' => 'm:stats', 'row_index' => 2, 'sort_order' => 0],
        ['slot_key' => 'lang', 'button_type' => 'callback', 'action_value' => 'm:lang', 'row_index' => 2, 'sort_order' => 1],
        ['slot_key' => 'bot_settings', 'button_type' => 'callback', 'action_value' => 'm:bot', 'row_index' => 3, 'sort_order' => 0],
        ['slot_key' => 'help', 'button_type' => 'callback', 'action_value' => 'm:help', 'row_index' => 3, 'sort_order' => 1],
    ];

    public function __construct(private readonly Connection $db) {}

    /** @return array<string, mixed> */
    public function getSettings(): array
    {
        $row = $this->db->fetchOne('SELECT * FROM `start_screen_settings` WHERE `id` = 1');
        return $row ?? [
            'id' => 1,
            'image_enabled' => 1,
            'default_image_file_id' => null,
            'current_image_file_id' => null,
        ];
    }

    public function isImageEnabled(): bool
    {
        $s = $this->getSettings();
        return ((int) ($s['image_enabled'] ?? 1)) === 1;
    }

    public function getEffectiveImageFileId(string $lang): ?string
    {
        $s = $this->getSettings();
        if (((int) ($s['image_enabled'] ?? 1)) !== 1) {
            return null;
        }
        $loc = $this->getLocale($lang);
        if (is_string($loc['image_file_id'] ?? null) && $loc['image_file_id'] !== '') {
            return $loc['image_file_id'];
        }
        $current = $s['current_image_file_id'] ?? null;
        return is_string($current) && $current !== '' ? $current : null;
    }

    public function setImageEnabled(bool $enabled, int $updatedBy): void
    {
        $this->db->execute(
            'INSERT INTO `start_screen_settings` (`id`, `image_enabled`, `updated_by`)
             VALUES (1, :en, :by)
             ON DUPLICATE KEY UPDATE `image_enabled` = VALUES(`image_enabled`), `updated_by` = VALUES(`updated_by`)',
            [':en' => $enabled ? 1 : 0, ':by' => $updatedBy]
        );
    }

    public function setCurrentImage(?string $fileId, int $updatedBy): void
    {
        $clean = ($fileId !== null && trim($fileId) !== '') ? substr(trim($fileId), 0, 255) : null;
        $curr = $this->getSettings();
        $default = $curr['default_image_file_id'] ?? null;
        // First uploaded image becomes the stored default if no default exists yet
        if ($clean !== null && (!is_string($default) || $default === '')) {
            $this->db->execute(
                'INSERT INTO `start_screen_settings` (`id`, `image_enabled`, `default_image_file_id`, `current_image_file_id`, `updated_by`)
                 VALUES (1, 1, :def, :cur, :by)
                 ON DUPLICATE KEY UPDATE `default_image_file_id` = VALUES(`default_image_file_id`), `current_image_file_id` = VALUES(`current_image_file_id`), `image_enabled` = 1, `updated_by` = VALUES(`updated_by`)',
                [':def' => $clean, ':cur' => $clean, ':by' => $updatedBy]
            );
            return;
        }
        $this->db->execute(
            'INSERT INTO `start_screen_settings` (`id`, `image_enabled`, `current_image_file_id`, `updated_by`)
             VALUES (1, :en, :cur, :by)
             ON DUPLICATE KEY UPDATE `current_image_file_id` = VALUES(`current_image_file_id`), `image_enabled` = VALUES(`image_enabled`), `updated_by` = VALUES(`updated_by`)',
            [':en' => $clean !== null ? 1 : 0, ':cur' => $clean, ':by' => $updatedBy]
        );
    }

    public function restoreDefaultImage(int $updatedBy): bool
    {
        $curr = $this->getSettings();
        $default = $curr['default_image_file_id'] ?? null;
        if (!is_string($default) || $default === '') {
            return false;
        }
        $this->db->execute(
            'UPDATE `start_screen_settings` SET `current_image_file_id` = :def, `image_enabled` = 1, `updated_by` = :by WHERE `id` = 1',
            [':def' => $default, ':by' => $updatedBy]
        );
        return true;
    }

    /** @return array<string, mixed> */
    public function getLocale(string $lang): array
    {
        $row = $this->db->fetchOne('SELECT * FROM `start_screen_locales` WHERE `language_code` = :lang', [':lang' => $lang]);
        return $row ?? [
            'language_code' => $lang,
            'title' => null,
            'description' => null,
            'image_file_id' => null,
        ];
    }

    public function setLocaleField(string $lang, string $field, ?string $value, int $updatedBy): bool
    {
        $allowed = ['title', 'description', 'image_file_id'];
        if (!in_array($field, $allowed, true)) {
            return false;
        }
        $maxLen = $field === 'description' ? 900 : 255;
        $clean = ($value !== null && trim($value) !== '') ? InputSanitizer::cleanText($value, $maxLen) : null;
        $this->db->execute(
            "INSERT INTO `start_screen_locales` (`language_code`, `{$field}`, `updated_by`)
             VALUES (:lang, :val, :by)
             ON DUPLICATE KEY UPDATE `{$field}` = VALUES(`{$field}`), `updated_by` = VALUES(`updated_by`)",
            [':lang' => $lang, ':val' => $clean, ':by' => $updatedBy]
        );
        return true;
    }

    /** @return list<array<string, mixed>> */
    public function listButtons(bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM `start_screen_buttons`';
        if ($onlyEnabled) {
            $sql .= ' WHERE `is_enabled` = 1';
        }
        $sql .= ' ORDER BY `row_index` ASC, `sort_order` ASC, `id` ASC';
        return $this->db->fetchAll($sql);
    }

    /** @return array<string, mixed>|null */
    public function getButton(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `start_screen_buttons` WHERE `id` = :id', [':id' => $id]);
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
                $out[$k] = $v;
            }
        }
        return $out;
    }

    public function updateButtonLabel(int $id, string $lang, ?string $label, int $updatedBy): bool
    {
        $btn = $this->getButton($id);
        if ($btn === null) {
            return false;
        }
        $labels = $this->decodeLabels(is_string($btn['labels_json'] ?? null) ? $btn['labels_json'] : null);
        $clean = $label !== null ? InputSanitizer::cleanText($label, 48) : '';
        if ($clean === '') {
            unset($labels[$lang]);
        } else {
            $labels[$lang] = $clean;
        }
        $json = $labels === [] ? null : json_encode($labels, JSON_UNESCAPED_UNICODE);
        $this->db->execute(
            'UPDATE `start_screen_buttons` SET `labels_json` = :json, `updated_by` = :by WHERE `id` = :id',
            [':json' => $json, ':by' => $updatedBy, ':id' => $id]
        );
        return true;
    }

    public function updateButtonUrl(int $id, string $url, int $updatedBy): bool
    {
        $btn = $this->getButton($id);
        if ($btn === null || ($btn['button_type'] ?? '') !== 'url') {
            return false;
        }
        $trimmed = trim($url);
        if (!InputSanitizer::isSafeHttpUrl($trimmed)) {
            return false;
        }
        $this->db->execute(
            'UPDATE `start_screen_buttons` SET `action_value` = :url, `updated_by` = :by WHERE `id` = :id',
            [':url' => substr($trimmed, 0, 512), ':by' => $updatedBy, ':id' => $id]
        );
        return true;
    }

    public function toggleButton(int $id, int $updatedBy): ?bool
    {
        $btn = $this->getButton($id);
        if ($btn === null) {
            return null;
        }
        $next = ((int) ($btn['is_enabled'] ?? 1)) === 1 ? 0 : 1;
        $this->db->execute(
            'UPDATE `start_screen_buttons` SET `is_enabled` = :en, `updated_by` = :by WHERE `id` = :id',
            [':en' => $next, ':by' => $updatedBy, ':id' => $id]
        );
        return $next === 1;
    }

    public function addCustomUrlButton(string $label, string $lang, string $url, int $updatedBy): ?int
    {
        $cleanLabel = InputSanitizer::cleanText($label, 48);
        $trimmedUrl = trim($url);
        if ($cleanLabel === '' || !InputSanitizer::isSafeHttpUrl($trimmedUrl)) {
            return null;
        }
        $maxRow = (int) ($this->db->fetchColumn('SELECT COALESCE(MAX(`row_index`), 3) FROM `start_screen_buttons`') ?? 3);
        $slot = 'url_' . bin2hex(random_bytes(4));
        $labels = json_encode([$lang => $cleanLabel], JSON_UNESCAPED_UNICODE);

        $this->db->execute(
            'INSERT INTO `start_screen_buttons` (`slot_key`, `button_type`, `action_value`, `labels_json`, `row_index`, `sort_order`, `is_enabled`, `updated_by`)
             VALUES (:slot, "url", :url, :labels, :row, 0, 1, :by)',
            [
                ':slot' => $slot,
                ':url' => substr($trimmedUrl, 0, 512),
                ':labels' => $labels,
                ':row' => min(20, $maxRow + 1),
                ':by' => $updatedBy,
            ]
        );
        return $this->db->lastInsertId();
    }

    public function deleteCustomButton(int $id): bool
    {
        $btn = $this->getButton($id);
        if ($btn === null || ($btn['button_type'] ?? '') !== 'url') {
            return false;
        }
        return $this->db->execute('DELETE FROM `start_screen_buttons` WHERE `id` = :id', [':id' => $id]) > 0;
    }

    public function restoreDefaults(int $updatedBy): void
    {
        $this->db->transaction(function () use ($updatedBy): void {
            // Reset localized text overrides & per-lang image overrides
            $this->db->execute(
                'UPDATE `start_screen_locales` SET `title` = NULL, `description` = NULL, `image_file_id` = NULL, `updated_by` = :by',
                [':by' => $updatedBy]
            );

            // Restore default image if one exists
            $curr = $this->getSettings();
            $defaultImg = is_string($curr['default_image_file_id'] ?? null) && $curr['default_image_file_id'] !== ''
                ? $curr['default_image_file_id']
                : null;
            $this->db->execute(
                'UPDATE `start_screen_settings` SET `image_enabled` = 1, `current_image_file_id` = :img, `updated_by` = :by WHERE `id` = 1',
                [':img' => $defaultImg, ':by' => $updatedBy]
            );

            // Reset buttons to built-in default layout
            $this->db->execute('DELETE FROM `start_screen_buttons` WHERE `button_type` = "url"');
            foreach (self::DEFAULT_BUTTON_ROWS as $row) {
                $this->db->execute(
                    'INSERT INTO `start_screen_buttons` (`slot_key`, `button_type`, `action_value`, `labels_json`, `row_index`, `sort_order`, `is_enabled`, `updated_by`)
                     VALUES (:slot, :type, :val, NULL, :r, :o, 1, :by)
                     ON DUPLICATE KEY UPDATE `action_value` = VALUES(`action_value`), `labels_json` = NULL, `row_index` = VALUES(`row_index`), `sort_order` = VALUES(`sort_order`), `is_enabled` = 1, `updated_by` = VALUES(`updated_by`)',
                    [
                        ':slot' => $row['slot_key'],
                        ':type' => $row['button_type'],
                        ':val' => $row['action_value'],
                        ':r' => $row['row_index'],
                        ':o' => $row['sort_order'],
                        ':by' => $updatedBy,
                    ]
                );
            }
        });
    }
}
