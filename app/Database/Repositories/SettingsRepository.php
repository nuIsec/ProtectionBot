<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;
use App\Security\InputSanitizer;

/**
 * Safe allowlisted accessor/mutator for per-group settings, protection settings,
 * CAPTCHA settings, welcome/goodbye, banned words, domains, and custom rules.
 */
final class SettingsRepository
{
    /** Strict allowlist of writable protection_settings columns */
    public const PROTECTION_COLUMNS = [
        'antispam_enabled', 'antispam_duplicate', 'antispam_ads', 'antispam_promo', 'antispam_links',
        'antispam_repeated_forward', 'antispam_suspicious_account', 'antispam_threshold', 'antispam_action', 'antispam_mute_minutes',
        'antiflood_enabled', 'antiflood_max_messages', 'antiflood_window_seconds', 'antiflood_repeated_chars',
        'antiflood_max_repeated_chars', 'antiflood_excessive_emoji', 'antiflood_max_emojis', 'antiflood_repeated_media',
        'antiflood_burst_detection', 'antiflood_delete_messages', 'antiflood_action', 'antiflood_mute_minutes', 'antiflood_progressive',
        'antiraid_enabled', 'antiraid_join_threshold', 'antiraid_window_seconds', 'antiraid_suspicious_pattern',
        'antiraid_action', 'antiraid_recovery_minutes', 'antiraid_active', 'antiraid_active_until',
        'links_enabled', 'links_block_external', 'links_block_tg_invite', 'links_block_tg_channel',
        'links_block_tg_group', 'links_block_shorteners', 'links_check_redirects', 'links_action', 'links_mute_minutes',
        'media_enabled', 'media_block_photo', 'media_block_video', 'media_block_gif', 'media_block_sticker',
        'media_block_document', 'media_block_audio', 'media_block_voice', 'media_block_video_note', 'media_block_contact',
        'media_block_location', 'media_block_poll', 'media_block_new_members', 'media_action', 'media_mute_minutes',
        'profanity_enabled', 'profanity_lang_ar', 'profanity_lang_en', 'profanity_lang_es', 'profanity_lang_ru',
        'profanity_lang_zh', 'profanity_normalize_obfuscation', 'profanity_delete', 'profanity_action', 'profanity_mute_minutes',
        'account_enabled', 'account_require_username', 'account_block_bots', 'account_block_unauth_invites',
        'account_block_rtl_override', 'account_block_suspicious_names', 'account_block_impersonation', 'account_action',
        'forward_enabled', 'forward_block_users', 'forward_block_channels', 'forward_block_bots', 'forward_block_all', 'forward_action',
        'mention_enabled', 'mention_max_per_message', 'mention_block_mass_tag', 'mention_action',
        'service_cleanup_enabled', 'service_delete_join', 'service_delete_leave', 'service_delete_pin', 'service_delete_title_photo',
        'poll_protection_enabled', 'custom_rules_enabled',
        'perm_send_messages', 'perm_send_media', 'perm_send_other', 'perm_add_web_previews', 'perm_invite_users', 'perm_pin_messages',
    ];

    public const CAPTCHA_COLUMNS = [
        'is_enabled', 'captcha_type', 'timeout_seconds', 'max_attempts', 'restrict_unverified',
        'fail_action', 'fail_mute_minutes', 'button_label', 'custom_message', 'custom_question',
        'custom_answer', 'delete_captcha_on_pass', 'exempt_trusted',
    ];

    public const GROUP_COLUMNS = [
        'delete_group_commands', 'max_warnings', 'warn_action', 'warn_mute_minutes', 'warn_ban_minutes',
        'warn_expiry_hours', 'delete_warn_notice_after', 'delete_admin_ai_command', 'delete_target_on_ai_command', 'notify_owner_missing_perms',
        'new_member_restrict_minutes', 'new_member_block_media', 'new_member_block_links', 'auto_delete_bot_notices_sec',
    ];

    public function __construct(private readonly Connection $db) {}

    /** @return array<string, mixed> */
    public function getGroupSettings(int $chatId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM `group_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]);
        return $row ?? [];
    }

    public function updateGroupField(int $chatId, string $column, mixed $value): bool
    {
        if (!in_array($column, self::GROUP_COLUMNS, true)) {
            return false;
        }
        $this->db->execute("UPDATE `group_settings` SET `{$column}` = :val WHERE `chat_id` = :cid", [':val' => $value, ':cid' => $chatId]);
        return true;
    }

    /** @return array<string, mixed> */
    public function getProtection(int $chatId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM `protection_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]);
        return $row ?? [];
    }

    public function updateProtectionField(int $chatId, string $column, mixed $value): bool
    {
        if (!in_array($column, self::PROTECTION_COLUMNS, true)) {
            return false;
        }
        $this->db->execute("UPDATE `protection_settings` SET `{$column}` = :val WHERE `chat_id` = :cid", [':val' => $value, ':cid' => $chatId]);
        return true;
    }

    public function toggleProtectionField(int $chatId, string $column): ?bool
    {
        if (!in_array($column, self::PROTECTION_COLUMNS, true)) {
            return null;
        }
        $current = $this->db->fetchColumn("SELECT `{$column}` FROM `protection_settings` WHERE `chat_id` = :cid", [':cid' => $chatId]);
        if ($current === false || $current === null) {
            return null;
        }
        $next = ((int) $current) === 1 ? 0 : 1;
        $this->updateProtectionField($chatId, $column, $next);
        return $next === 1;
    }

    /** @return array<string, mixed> */
    public function getCaptcha(int $chatId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM `captcha_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]);
        return $row ?? [];
    }

    public function updateCaptchaField(int $chatId, string $column, mixed $value): bool
    {
        if (!in_array($column, self::CAPTCHA_COLUMNS, true)) {
            return false;
        }
        $this->db->execute("UPDATE `captcha_settings` SET `{$column}` = :val WHERE `chat_id` = :cid", [':val' => $value, ':cid' => $chatId]);
        return true;
    }

    public function toggleCaptchaField(int $chatId, string $column): ?bool
    {
        if (!in_array($column, self::CAPTCHA_COLUMNS, true)) {
            return null;
        }
        $current = $this->db->fetchColumn("SELECT `{$column}` FROM `captcha_settings` WHERE `chat_id` = :cid", [':cid' => $chatId]);
        if ($current === false || $current === null) {
            return null;
        }
        $next = ((int) $current) === 1 ? 0 : 1;
        $this->updateCaptchaField($chatId, $column, $next);
        return $next === 1;
    }

    /** @return array<string, mixed> */
    public function getWelcome(int $chatId): array
    {
        return $this->db->fetchOne('SELECT * FROM `welcome_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]) ?? [];
    }

    public function updateWelcome(int $chatId, array $fields): void
    {
        $allowed = ['is_enabled', 'message_template', 'templates_json', 'variations_json', 'buttons_json', 'media_type', 'media_file_id', 'delete_previous', 'last_welcome_message_id', 'auto_delete_seconds', 'integrate_captcha'];
        $sets = [];
        $params = [':cid' => $chatId];
        foreach ($fields as $col => $val) {
            if (!in_array($col, $allowed, true)) {
                continue;
            }
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $val;
        }
        if ($sets !== []) {
            $this->db->execute('UPDATE `welcome_settings` SET ' . implode(', ', $sets) . ' WHERE `chat_id` = :cid', $params);
        }
    }

    /** @return array<string, mixed> */
    public function getGoodbye(int $chatId): array
    {
        return $this->db->fetchOne('SELECT * FROM `goodbye_settings` WHERE `chat_id` = :cid', [':cid' => $chatId]) ?? [];
    }

    public function updateGoodbye(int $chatId, array $fields): void
    {
        $allowed = ['is_enabled', 'message_template', 'templates_json', 'variations_json', 'buttons_json', 'media_type', 'media_file_id', 'auto_delete_seconds'];
        $sets = [];
        $params = [':cid' => $chatId];
        foreach ($fields as $col => $val) {
            if (!in_array($col, $allowed, true)) {
                continue;
            }
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $val;
        }
        if ($sets !== []) {
            $this->db->execute('UPDATE `goodbye_settings` SET ' . implode(', ', $sets) . ' WHERE `chat_id` = :cid', $params);
        }
    }

    // ---- Banned Words ----

    /** @return list<array<string, mixed>> */
    public function getBannedWords(int $chatId, int $limit = 200): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `banned_words` WHERE `chat_id` = :cid OR `chat_id` IS NULL ORDER BY `id` DESC LIMIT {$limit}",
            [':cid' => $chatId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function listGroupBannedWords(int $chatId, int $page = 1, int $perPage = 10): array
    {
        $offset = max(0, ($page - 1) * $perPage);
        return $this->db->fetchAll(
            "SELECT * FROM `banned_words` WHERE `chat_id` = :cid ORDER BY `id` DESC LIMIT {$perPage} OFFSET {$offset}",
            [':cid' => $chatId]
        );
    }

    public function addBannedWord(int $chatId, string $word, int $addedBy, string $listName = 'default', ?string $lang = null): bool
    {
        $trimmed = InputSanitizer::cleanText($word, 190);
        if ($trimmed === '') {
            return false;
        }
        $norm = InputSanitizer::normalizeForMatching($trimmed);
        if ($norm === '') {
            return false;
        }
        $this->db->execute(
            'INSERT INTO `banned_words` (`chat_id`, `list_name`, `word`, `normalized_word`, `language_code`, `added_by`)
             VALUES (:cid, :list, :word, :norm, :lang, :by)',
            [':cid' => $chatId, ':list' => substr($listName, 0, 64), ':word' => $trimmed, ':norm' => $norm, ':lang' => $lang, ':by' => $addedBy]
        );
        return true;
    }

    public function removeBannedWord(int $chatId, int $wordId): void
    {
        $this->db->execute('DELETE FROM `banned_words` WHERE `id` = :id AND `chat_id` = :cid', [':id' => $wordId, ':cid' => $chatId]);
    }

    // ---- Profanity Exceptions (Allowlist) ----

    /** @return list<array<string, mixed>> */
    public function getProfanityExceptions(int $chatId, int $limit = 200): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `profanity_exceptions` WHERE `chat_id` = :cid OR `chat_id` IS NULL ORDER BY `id` DESC LIMIT {$limit}",
            [':cid' => $chatId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function listProfanityExceptions(int $chatId, int $page = 1, int $perPage = 10): array
    {
        $offset = max(0, ($page - 1) * $perPage);
        return $this->db->fetchAll(
            "SELECT * FROM `profanity_exceptions` WHERE `chat_id` = :cid ORDER BY `id` DESC LIMIT {$perPage} OFFSET {$offset}",
            [':cid' => $chatId]
        );
    }

    public function addProfanityException(?int $chatId, string $word, int $addedBy): bool
    {
        $trimmed = InputSanitizer::cleanText($word, 190);
        if ($trimmed === '') {
            return false;
        }
        $norm = InputSanitizer::normalizeForMatching($trimmed);
        if ($norm === '') {
            return false;
        }
        $this->db->execute(
            'INSERT INTO `profanity_exceptions` (`chat_id`, `word`, `normalized_word`, `added_by`)
             VALUES (:cid, :word, :norm, :by)',
            [':cid' => $chatId, ':word' => $trimmed, ':norm' => $norm, ':by' => $addedBy]
        );
        return true;
    }

    public function removeProfanityException(int $chatId, int $excId): void
    {
        $this->db->execute('DELETE FROM `profanity_exceptions` WHERE `id` = :id AND `chat_id` = :cid', [':id' => $excId, ':cid' => $chatId]);
    }

    // ---- Domains (Allowlist / Blocklist) ----

    /** @return list<array<string, mixed>> */
    public function getDomains(int $chatId, string $type): array
    {
        $table = $type === 'allow' ? 'allowed_domains' : 'blocked_domains';
        return $this->db->fetchAll("SELECT * FROM `{$table}` WHERE `chat_id` = :cid ORDER BY `domain` ASC", [':cid' => $chatId]);
    }

    public function addDomain(int $chatId, string $type, string $domain, int $addedBy): bool
    {
        $norm = InputSanitizer::normalizeDomain($domain);
        if ($norm === '') {
            return false;
        }
        $table = $type === 'allow' ? 'allowed_domains' : 'blocked_domains';
        $this->db->execute(
            "INSERT IGNORE INTO `{$table}` (`chat_id`, `domain`, `added_by`) VALUES (:cid, :dom, :by)",
            [':cid' => $chatId, ':dom' => $norm, ':by' => $addedBy]
        );
        return true;
    }

    public function removeDomain(int $chatId, string $type, int $domainId): void
    {
        $table = $type === 'allow' ? 'allowed_domains' : 'blocked_domains';
        $this->db->execute("DELETE FROM `{$table}` WHERE `id` = :id AND `chat_id` = :cid", [':id' => $domainId, ':cid' => $chatId]);
    }

    // ---- Custom Rules ----

    /** @return list<array<string, mixed>> */
    public function getCustomRules(int $chatId, bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM `custom_rules` WHERE `chat_id` = :cid' . ($onlyEnabled ? ' AND `is_enabled` = 1' : '') . ' ORDER BY `id` DESC';
        return $this->db->fetchAll($sql, [':cid' => $chatId]);
    }

    public function addCustomRule(int $chatId, string $name, string $matchType, string $pattern, string $action, int $createdBy, ?string $responseText = null, int $durationMin = 0): bool
    {
        $allowedMatch = ['contains', 'exact', 'starts_with', 'ends_with', 'regex'];
        $allowedAction = ['delete', 'warn', 'mute', 'kick', 'ban', 'reply'];
        if (!in_array($matchType, $allowedMatch, true) || !in_array($action, $allowedAction, true)) {
            return false;
        }
        if ($matchType === 'regex' && !InputSanitizer::isSafeRegex($pattern)) {
            return false;
        }
        $this->db->execute(
            'INSERT INTO `custom_rules` (`chat_id`, `rule_name`, `match_type`, `pattern`, `action`, `action_duration_minutes`, `response_text`, `is_enabled`, `created_by`)
             VALUES (:cid, :name, :mt, :pat, :act, :dur, :resp, 1, :by)',
            [
                ':cid' => $chatId,
                ':name' => InputSanitizer::cleanText($name, 100),
                ':mt' => $matchType,
                ':pat' => InputSanitizer::cleanText($pattern, 255),
                ':act' => $action,
                ':dur' => max(0, $durationMin),
                ':resp' => $responseText !== null ? InputSanitizer::cleanText($responseText, 1000) : null,
                ':by' => $createdBy,
            ]
        );
        return true;
    }

    public function removeCustomRule(int $chatId, int $ruleId): void
    {
        $this->db->execute('DELETE FROM `custom_rules` WHERE `id` = :id AND `chat_id` = :cid', [':id' => $ruleId, ':cid' => $chatId]);
    }

    // ---- Bot Global Settings ----

    public function getBotSetting(string $key, ?string $default = null): ?string
    {
        $val = $this->db->fetchColumn('SELECT `setting_value` FROM `bot_settings` WHERE `setting_key` = :k', [':k' => $key]);
        return is_string($val) ? $val : $default;
    }

    public function setBotSetting(string $key, string $value, int $updatedBy, string $type = 'string'): void
    {
        $this->db->execute(
            'INSERT INTO `bot_settings` (`setting_key`, `setting_value`, `value_type`, `updated_by`)
             VALUES (:k, :v, :t, :by)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_by` = VALUES(`updated_by`)',
            [':k' => $key, ':v' => $value, ':t' => $type, ':by' => $updatedBy]
        );
    }
}
