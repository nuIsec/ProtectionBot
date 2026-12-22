-- Sentinel AI Guard — Consolidated MySQL / MariaDB Schema (Reference)
-- Compatible with MySQL 8.0+ and MariaDB 10.6+
-- Character Set: utf8mb4 / utf8mb4_unicode_ci
--
-- Recommended setup: run `php migrate.php` instead of importing manually,
-- so migrations are tracked idempotently in `schema_migrations`.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `version` VARCHAR(120) NOT NULL,
    `batch` INT UNSIGNED NOT NULL DEFAULT 1,
    `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_schema_migrations_version` (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 001: Core Tables
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `bot_settings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `setting_key` VARCHAR(100) NOT NULL,
    `setting_value` TEXT NULL,
    `value_type` ENUM('string','int','bool','json') NOT NULL DEFAULT 'string',
    `updated_by` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bot_settings_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `telegram_id` BIGINT NOT NULL,
    `username` VARCHAR(64) NULL,
    `first_name` VARCHAR(255) NOT NULL DEFAULT '',
    `last_name` VARCHAR(255) NULL,
    `language_code` VARCHAR(10) NOT NULL DEFAULT 'ar',
    `is_bot` TINYINT(1) NOT NULL DEFAULT 0,
    `is_global_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `is_owner` TINYINT(1) NOT NULL DEFAULT 0,
    `is_banned_globally` TINYINT(1) NOT NULL DEFAULT 0,
    `is_bot_banned` TINYINT(1) NOT NULL DEFAULT 0,
    `banned_reason` VARCHAR(255) NULL,
    `last_private_at` DATETIME NULL,
    `first_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_telegram_id` (`telegram_id`),
    KEY `idx_users_username` (`username`),
    KEY `idx_users_lang` (`language_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `groups` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `title` VARCHAR(255) NOT NULL DEFAULT '',
    `username` VARCHAR(64) NULL,
    `type` ENUM('group','supergroup') NOT NULL DEFAULT 'supergroup',
    `owner_telegram_id` BIGINT NULL,
    `language_code` VARCHAR(10) NOT NULL DEFAULT 'ar',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `bot_is_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `bot_can_delete` TINYINT(1) NOT NULL DEFAULT 0,
    `bot_can_restrict` TINYINT(1) NOT NULL DEFAULT 0,
    `bot_can_invite` TINYINT(1) NOT NULL DEFAULT 0,
    `bot_can_promote` TINYINT(1) NOT NULL DEFAULT 0,
    `bot_can_pin` TINYINT(1) NOT NULL DEFAULT 0,
    `member_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `log_channel_id` BIGINT NULL,
    `emergency_lockdown` TINYINT(1) NOT NULL DEFAULT 0,
    `lockdown_until` DATETIME NULL,
    `added_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_groups_chat_id` (`chat_id`),
    KEY `idx_groups_owner` (`owner_telegram_id`),
    KEY `idx_groups_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `delete_group_commands` TINYINT(1) NOT NULL DEFAULT 1,
    `max_warnings` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `warn_action` ENUM('none','mute','kick','ban') NOT NULL DEFAULT 'mute',
    `warn_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 60,
    `warn_ban_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `warn_expiry_hours` INT UNSIGNED NOT NULL DEFAULT 168,
    `delete_warn_notice_after` INT UNSIGNED NOT NULL DEFAULT 0,
    `delete_admin_ai_command` TINYINT(1) NOT NULL DEFAULT 1,
    `delete_target_on_ai_command` TINYINT(1) NOT NULL DEFAULT 1,
    `notify_owner_missing_perms` TINYINT(1) NOT NULL DEFAULT 1,
    `new_member_restrict_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `new_member_block_media` TINYINT(1) NOT NULL DEFAULT 0,
    `new_member_block_links` TINYINT(1) NOT NULL DEFAULT 0,
    `auto_delete_bot_notices_sec` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_group_settings_chat` (`chat_id`),
    CONSTRAINT `fk_group_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_admins` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `status` ENUM('creator','administrator') NOT NULL DEFAULT 'administrator',
    `can_manage_chat` TINYINT(1) NOT NULL DEFAULT 0,
    `can_delete_messages` TINYINT(1) NOT NULL DEFAULT 0,
    `can_restrict_members` TINYINT(1) NOT NULL DEFAULT 0,
    `can_promote_members` TINYINT(1) NOT NULL DEFAULT 0,
    `can_change_info` TINYINT(1) NOT NULL DEFAULT 0,
    `can_invite_users` TINYINT(1) NOT NULL DEFAULT 0,
    `can_pin_messages` TINYINT(1) NOT NULL DEFAULT 0,
    `custom_title` VARCHAR(64) NULL,
    `synced_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_group_admins_chat_user` (`chat_id`, `user_id`),
    KEY `idx_group_admins_user` (`user_id`),
    CONSTRAINT `fk_group_admins_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_moderators` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `can_warn` TINYINT(1) NOT NULL DEFAULT 1,
    `can_mute` TINYINT(1) NOT NULL DEFAULT 1,
    `can_ban` TINYINT(1) NOT NULL DEFAULT 0,
    `can_kick` TINYINT(1) NOT NULL DEFAULT 0,
    `can_delete` TINYINT(1) NOT NULL DEFAULT 1,
    `can_use_ai` TINYINT(1) NOT NULL DEFAULT 0,
    `can_configure` TINYINT(1) NOT NULL DEFAULT 0,
    `granted_by` BIGINT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_group_moderators_chat_user` (`chat_id`, `user_id`),
    KEY `idx_group_moderators_user` (`user_id`),
    CONSTRAINT `fk_group_moderators_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_exemptions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `exemption_type` ENUM('trusted','captcha','links','media','spam','flood','profanity','ai','all') NOT NULL DEFAULT 'trusted',
    `reason` VARCHAR(255) NULL,
    `added_by` BIGINT NOT NULL,
    `expires_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_exemptions` (`chat_id`, `user_id`, `exemption_type`),
    KEY `idx_user_exemptions_lookup` (`chat_id`, `user_id`),
    CONSTRAINT `fk_user_exemptions_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `translations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `language_code` VARCHAR(10) NOT NULL,
    `trans_key` VARCHAR(150) NOT NULL,
    `trans_value` TEXT NOT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_translations_lang_key` (`language_code`, `trans_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `welcome_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `message_template` TEXT NULL,
    `templates_json` JSON NULL,
    `variations_json` JSON NULL,
    `buttons_json` JSON NULL,
    `media_type` ENUM('none','photo','video','animation','document','sticker') NOT NULL DEFAULT 'none',
    `media_file_id` VARCHAR(255) NULL,
    `delete_previous` TINYINT(1) NOT NULL DEFAULT 1,
    `last_welcome_message_id` BIGINT NULL,
    `auto_delete_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `integrate_captcha` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_welcome_settings_chat` (`chat_id`),
    CONSTRAINT `fk_welcome_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `goodbye_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `message_template` TEXT NULL,
    `templates_json` JSON NULL,
    `variations_json` JSON NULL,
    `buttons_json` JSON NULL,
    `media_type` ENUM('none','photo','video','animation','document','sticker') NOT NULL DEFAULT 'none',
    `media_file_id` VARCHAR(255) NULL,
    `auto_delete_seconds` INT UNSIGNED NOT NULL DEFAULT 60,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_goodbye_settings_chat` (`chat_id`),
    CONSTRAINT `fk_goodbye_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `bot_settings` (`setting_key`, `setting_value`, `value_type`) VALUES
    ('default_language', 'ar', 'string'),
    ('maintenance_mode', '0', 'bool'),
    ('allow_public_groups', '1', 'bool'),
    ('global_ai_enabled', '1', 'bool');

-- ---------------------------------------------------------------------------
-- 002: Protection Tables
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `protection_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `antispam_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_duplicate` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_ads` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_promo` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_links` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_repeated_forward` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_suspicious_account` TINYINT(1) NOT NULL DEFAULT 1,
    `antispam_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `antispam_action` ENUM('delete','warn','mute','kick','ban') NOT NULL DEFAULT 'warn',
    `antispam_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 30,
    `antiflood_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_max_messages` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `antiflood_window_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `antiflood_repeated_chars` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_max_repeated_chars` TINYINT UNSIGNED NOT NULL DEFAULT 12,
    `antiflood_excessive_emoji` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_max_emojis` TINYINT UNSIGNED NOT NULL DEFAULT 15,
    `antiflood_repeated_media` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_burst_detection` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_delete_messages` TINYINT(1) NOT NULL DEFAULT 1,
    `antiflood_action` ENUM('delete','warn','mute','kick','ban') NOT NULL DEFAULT 'mute',
    `antiflood_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 15,
    `antiflood_progressive` TINYINT(1) NOT NULL DEFAULT 1,
    `antiraid_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `antiraid_join_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 8,
    `antiraid_window_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    `antiraid_suspicious_pattern` TINYINT(1) NOT NULL DEFAULT 1,
    `antiraid_action` ENUM('captcha_escalate','restrict_joins','lockdown','kick_new') NOT NULL DEFAULT 'captcha_escalate',
    `antiraid_recovery_minutes` INT UNSIGNED NOT NULL DEFAULT 15,
    `antiraid_active` TINYINT(1) NOT NULL DEFAULT 0,
    `antiraid_active_until` DATETIME NULL,
    `links_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `links_block_external` TINYINT(1) NOT NULL DEFAULT 1,
    `links_block_tg_invite` TINYINT(1) NOT NULL DEFAULT 1,
    `links_block_tg_channel` TINYINT(1) NOT NULL DEFAULT 1,
    `links_block_tg_group` TINYINT(1) NOT NULL DEFAULT 1,
    `links_block_shorteners` TINYINT(1) NOT NULL DEFAULT 1,
    `links_check_redirects` TINYINT(1) NOT NULL DEFAULT 0,
    `links_action` ENUM('delete','warn','mute','kick','ban') NOT NULL DEFAULT 'delete',
    `links_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 30,
    `media_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_photo` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_video` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_gif` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_sticker` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_document` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_audio` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_voice` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_video_note` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_contact` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_location` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_poll` TINYINT(1) NOT NULL DEFAULT 0,
    `media_block_new_members` TINYINT(1) NOT NULL DEFAULT 0,
    `media_action` ENUM('delete','warn','mute') NOT NULL DEFAULT 'delete',
    `media_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 15,
    `profanity_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_lang_ar` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_lang_en` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_lang_es` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_lang_ru` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_lang_zh` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_normalize_obfuscation` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_delete` TINYINT(1) NOT NULL DEFAULT 1,
    `profanity_action` ENUM('delete','warn','mute','ban') NOT NULL DEFAULT 'warn',
    `profanity_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 60,
    `account_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `account_require_username` TINYINT(1) NOT NULL DEFAULT 0,
    `account_block_bots` TINYINT(1) NOT NULL DEFAULT 1,
    `account_block_unauth_invites` TINYINT(1) NOT NULL DEFAULT 0,
    `account_block_rtl_override` TINYINT(1) NOT NULL DEFAULT 1,
    `account_block_suspicious_names` TINYINT(1) NOT NULL DEFAULT 1,
    `account_block_impersonation` TINYINT(1) NOT NULL DEFAULT 0,
    `account_action` ENUM('delete','warn','mute','kick') NOT NULL DEFAULT 'warn',
    `forward_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `forward_block_users` TINYINT(1) NOT NULL DEFAULT 0,
    `forward_block_channels` TINYINT(1) NOT NULL DEFAULT 1,
    `forward_block_bots` TINYINT(1) NOT NULL DEFAULT 1,
    `forward_block_all` TINYINT(1) NOT NULL DEFAULT 0,
    `forward_action` ENUM('delete','warn','mute') NOT NULL DEFAULT 'delete',
    `mention_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `mention_max_per_message` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `mention_block_mass_tag` TINYINT(1) NOT NULL DEFAULT 1,
    `mention_action` ENUM('delete','warn','mute') NOT NULL DEFAULT 'warn',
    `service_cleanup_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `service_delete_join` TINYINT(1) NOT NULL DEFAULT 1,
    `service_delete_leave` TINYINT(1) NOT NULL DEFAULT 1,
    `service_delete_pin` TINYINT(1) NOT NULL DEFAULT 0,
    `service_delete_title_photo` TINYINT(1) NOT NULL DEFAULT 0,
    `poll_protection_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `custom_rules_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `perm_send_messages` TINYINT(1) NOT NULL DEFAULT 1,
    `perm_send_media` TINYINT(1) NOT NULL DEFAULT 1,
    `perm_send_other` TINYINT(1) NOT NULL DEFAULT 1,
    `perm_add_web_previews` TINYINT(1) NOT NULL DEFAULT 0,
    `perm_invite_users` TINYINT(1) NOT NULL DEFAULT 1,
    `perm_pin_messages` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_protection_settings_chat` (`chat_id`),
    CONSTRAINT `fk_protection_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `captcha_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `captcha_type` ENUM('math','random_number','text','button','multiple_choice','custom_question') NOT NULL DEFAULT 'math',
    `timeout_seconds` INT UNSIGNED NOT NULL DEFAULT 120,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `restrict_unverified` TINYINT(1) NOT NULL DEFAULT 1,
    `fail_action` ENUM('kick','mute','ban') NOT NULL DEFAULT 'kick',
    `fail_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 60,
    `button_label` VARCHAR(100) NULL,
    `custom_message` TEXT NULL,
    `custom_question` TEXT NULL,
    `custom_answer` VARCHAR(255) NULL,
    `delete_captcha_on_pass` TINYINT(1) NOT NULL DEFAULT 1,
    `exempt_trusted` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_captcha_settings_chat` (`chat_id`),
    CONSTRAINT `fk_captcha_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `captcha_challenges` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `challenge_type` VARCHAR(32) NOT NULL,
    `expected_answer_hash` VARCHAR(128) NOT NULL,
    `message_id` BIGINT NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `status` ENUM('pending','passed','failed','expired') NOT NULL DEFAULT 'pending',
    `active_key` VARCHAR(64) NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `resolved_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_captcha_active_key` (`active_key`),
    KEY `idx_captcha_pending` (`chat_id`, `user_id`, `status`),
    KEY `idx_captcha_expiry` (`status`, `expires_at`),
    CONSTRAINT `fk_captcha_challenges_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `banned_words` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NULL,
    `list_name` VARCHAR(64) NOT NULL DEFAULT 'default',
    `word` VARCHAR(191) NOT NULL,
    `normalized_word` VARCHAR(191) NOT NULL,
    `language_code` VARCHAR(10) NULL,
    `is_regex` TINYINT(1) NOT NULL DEFAULT 0,
    `severity` ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
    `added_by` BIGINT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_banned_words_chat` (`chat_id`, `list_name`),
    KEY `idx_banned_words_norm` (`normalized_word`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `allowed_domains` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `domain` VARCHAR(255) NOT NULL,
    `added_by` BIGINT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_allowed_domains` (`chat_id`, `domain`),
    CONSTRAINT `fk_allowed_domains_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `blocked_domains` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `domain` VARCHAR(255) NOT NULL,
    `added_by` BIGINT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_blocked_domains` (`chat_id`, `domain`),
    CONSTRAINT `fk_blocked_domains_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `custom_rules` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `rule_name` VARCHAR(100) NOT NULL,
    `match_type` ENUM('contains','exact','starts_with','ends_with','regex') NOT NULL DEFAULT 'contains',
    `pattern` VARCHAR(255) NOT NULL,
    `action` ENUM('delete','warn','mute','kick','ban','reply') NOT NULL DEFAULT 'delete',
    `action_duration_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `response_text` TEXT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by` BIGINT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_custom_rules_chat` (`chat_id`, `is_enabled`),
    CONSTRAINT `fk_custom_rules_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `flood_tracker` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `event_type` VARCHAR(32) NOT NULL,
    `fingerprint` VARCHAR(64) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_flood_lookup` (`chat_id`, `user_id`, `event_type`, `created_at`),
    KEY `idx_flood_raid` (`chat_id`, `event_type`, `created_at`),
    KEY `idx_flood_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 003: AI System Tables
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `ai_providers` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slug` VARCHAR(32) NOT NULL,
    `display_name` VARCHAR(64) NOT NULL,
    `base_url` VARCHAR(255) NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_providers_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ai_providers` (`slug`, `display_name`, `base_url`, `is_enabled`) VALUES
    ('gemini', 'Google Gemini', 'https://generativelanguage.googleapis.com/v1beta', 1),
    ('groq', 'Groq', 'https://api.groq.com/openai/v1', 1),
    ('openrouter', 'OpenRouter', 'https://openrouter.ai/api/v1', 1);

CREATE TABLE IF NOT EXISTS `ai_api_keys` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `owner_user_id` BIGINT NOT NULL,
    `provider_slug` VARCHAR(32) NOT NULL,
    `label` VARCHAR(80) NOT NULL DEFAULT '',
    `api_key_encrypted` TEXT NOT NULL,
    `key_fingerprint` VARCHAR(24) NOT NULL,
    `key_last4` VARCHAR(8) NOT NULL,
    `preferred_model` VARCHAR(120) NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `is_fallback` TINYINT(1) NOT NULL DEFAULT 0,
    `fallback_priority` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `last_tested_at` DATETIME NULL,
    `last_test_status` ENUM('untested','valid','invalid','error') NOT NULL DEFAULT 'untested',
    `last_used_at` DATETIME NULL,
    `total_requests` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_requests` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_keys_owner` (`owner_user_id`, `provider_slug`, `is_enabled`),
    KEY `idx_ai_keys_default` (`owner_user_id`, `is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `mode` ENUM('autonomous','admin_requested','selected_moderators','hybrid') NOT NULL DEFAULT 'admin_requested',
    `personality` TEXT NULL,
    `strictness` ENUM('lenient','balanced','strict') NOT NULL DEFAULT 'balanced',
    `allowed_topics` TEXT NULL,
    `prohibited_content` TEXT NULL,
    `custom_rules` TEXT NULL,
    `warning_style` ENUM('polite','firm','brief') NOT NULL DEFAULT 'polite',
    `response_language` VARCHAR(10) NOT NULL DEFAULT 'ar',
    `min_confidence` DECIMAL(3,2) NOT NULL DEFAULT 0.75,
    `auto_delete` TINYINT(1) NOT NULL DEFAULT 1,
    `auto_warn` TINYINT(1) NOT NULL DEFAULT 1,
    `max_warnings` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `mute_duration_minutes` INT UNSIGNED NOT NULL DEFAULT 60,
    `ban_after_warnings` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `exempt_admins` TINYINT(1) NOT NULL DEFAULT 1,
    `mod_insults` TINYINT(1) NOT NULL DEFAULT 1,
    `mod_spam` TINYINT(1) NOT NULL DEFAULT 1,
    `mod_scam` TINYINT(1) NOT NULL DEFAULT 1,
    `mod_hate` TINYINT(1) NOT NULL DEFAULT 1,
    `mod_nsfw` TINYINT(1) NOT NULL DEFAULT 1,
    `mod_offtopic` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_settings_chat` (`chat_id`),
    CONSTRAINT `fk_ai_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_group_assignments` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `authorized_key_owner_id` BIGINT NOT NULL,
    `api_key_id` BIGINT UNSIGNED NULL,
    `provider_slug` VARCHAR(32) NOT NULL DEFAULT 'gemini',
    `model_id` VARCHAR(120) NULL,
    `assigned_by` BIGINT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_assignment_chat` (`chat_id`),
    KEY `idx_ai_assignment_owner` (`authorized_key_owner_id`),
    CONSTRAINT `fk_ai_assignment_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_permissions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `can_request_moderation` TINYINT(1) NOT NULL DEFAULT 1,
    `can_delete` TINYINT(1) NOT NULL DEFAULT 1,
    `can_warn` TINYINT(1) NOT NULL DEFAULT 1,
    `can_mute` TINYINT(1) NOT NULL DEFAULT 1,
    `can_ban` TINYINT(1) NOT NULL DEFAULT 0,
    `can_restrict_media` TINYINT(1) NOT NULL DEFAULT 1,
    `can_restrict_links` TINYINT(1) NOT NULL DEFAULT 1,
    `granted_by` BIGINT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_permissions_chat_user` (`chat_id`, `user_id`),
    CONSTRAINT `fk_ai_permissions_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_moderation_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `trigger_type` ENUM('autonomous','admin_reply','private_assistant','escalation') NOT NULL,
    `provider_slug` VARCHAR(32) NOT NULL,
    `model_id` VARCHAR(120) NULL,
    `actor_user_id` BIGINT NULL,
    `target_user_id` BIGINT NULL,
    `message_id` BIGINT NULL,
    `requested_action` VARCHAR(64) NULL,
    `executed_action` VARCHAR(64) NULL,
    `confidence` DECIMAL(4,3) NULL,
    `category` VARCHAR(64) NULL,
    `decision` ENUM('executed','rejected_auth','rejected_policy','escalated','no_action','error') NOT NULL,
    `reason` VARCHAR(500) NULL,
    `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_mod_logs_chat` (`chat_id`, `created_at`),
    KEY `idx_ai_mod_logs_decision` (`decision`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_escalations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `target_user_id` BIGINT NOT NULL,
    `message_id` BIGINT NOT NULL,
    `suggested_action` VARCHAR(32) NOT NULL,
    `category` VARCHAR(64) NOT NULL,
    `confidence` DECIMAL(4,3) NOT NULL,
    `excerpt` VARCHAR(500) NOT NULL DEFAULT '',
    `status` ENUM('pending','approved','dismissed') NOT NULL DEFAULT 'pending',
    `resolved_by` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `resolved_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ai_escalations_status` (`chat_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 004: Moderation, Logging, Scheduling & State Tables
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `moderation_actions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `target_user_id` BIGINT NOT NULL,
    `actor_user_id` BIGINT NULL,
    `source` ENUM('admin','moderator','protection','captcha','ai_auto','ai_reply','system') NOT NULL,
    `action_type` VARCHAR(48) NOT NULL,
    `reason` VARCHAR(500) NULL,
    `duration_seconds` INT UNSIGNED NULL,
    `issued_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `message_id` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_mod_actions_chat_date` (`chat_id`, `created_at`),
    KEY `idx_mod_actions_target` (`chat_id`, `target_user_id`),
    KEY `idx_mod_actions_type` (`action_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_warnings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `issued_by` BIGINT NULL,
    `source` VARCHAR(32) NOT NULL DEFAULT 'manual',
    `reason` VARCHAR(500) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `expires_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_warnings_active` (`chat_id`, `user_id`, `is_active`),
    KEY `idx_user_warnings_exp` (`is_active`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_mutes` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `muted_by` BIGINT NULL,
    `reason` VARCHAR(500) NULL,
    `restriction_scope` VARCHAR(64) NOT NULL DEFAULT 'all',
    `issued_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `unmuted_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_mutes_active` (`chat_id`, `user_id`, `is_active`),
    KEY `idx_user_mutes_exp` (`is_active`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_bans` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `banned_by` BIGINT NULL,
    `reason` VARCHAR(500) NULL,
    `issued_at` DATETIME NOT NULL,
    `expires_at` DATETIME NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `unbanned_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_bans_active` (`chat_id`, `user_id`, `is_active`),
    KEY `idx_user_bans_exp` (`is_active`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NULL,
    `message_id` BIGINT NOT NULL,
    `message_type` VARCHAR(32) NOT NULL DEFAULT 'text',
    `action_taken` VARCHAR(48) NOT NULL DEFAULT 'processed',
    `module` VARCHAR(48) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_msg_logs_chat` (`chat_id`, `created_at`),
    KEY `idx_msg_logs_action` (`action_taken`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NULL,
    `actor_user_id` BIGINT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `details_json` JSON NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_logs_chat` (`chat_id`, `created_at`),
    KEY `idx_audit_logs_event` (`event_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webhook_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `update_id` BIGINT NOT NULL,
    `update_type` VARCHAR(48) NOT NULL,
    `chat_id` BIGINT NULL,
    `user_id` BIGINT NULL,
    `status` ENUM('processing','processed','duplicate','failed') NOT NULL DEFAULT 'processing',
    `error_message` VARCHAR(500) NULL,
    `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_webhook_update_id` (`update_id`),
    KEY `idx_webhook_logs_created` (`created_at`),
    KEY `idx_webhook_logs_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `scheduled_tasks` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `task_type` VARCHAR(48) NOT NULL,
    `chat_id` BIGINT NULL,
    `user_id` BIGINT NULL,
    `payload_json` JSON NULL,
    `run_at` DATETIME NOT NULL,
    `status` ENUM('pending','running','done','failed','cancelled') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `last_error` VARCHAR(500) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_scheduled_due` (`status`, `run_at`),
    KEY `idx_scheduled_lookup` (`task_type`, `chat_id`, `user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `bucket_key` VARCHAR(160) NOT NULL,
    `hits` INT UNSIGNED NOT NULL DEFAULT 1,
    `window_start` INT UNSIGNED NOT NULL,
    `expires_at` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rate_limits_bucket` (`bucket_key`),
    KEY `idx_rate_limits_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `conversation_states` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT NOT NULL,
    `state_key` VARCHAR(64) NOT NULL,
    `chat_id` BIGINT NULL,
    `context_json` JSON NULL,
    `expires_at` DATETIME NOT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_conversation_user` (`user_id`),
    KEY `idx_conversation_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `callback_tokens` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `token` VARCHAR(24) NOT NULL,
    `owner_user_id` BIGINT NOT NULL,
    `action_type` VARCHAR(48) NOT NULL,
    `chat_id` BIGINT NULL,
    `payload_json` JSON NOT NULL,
    `used` TINYINT(1) NOT NULL DEFAULT 0,
    `expires_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_callback_tokens_token` (`token`),
    KEY `idx_callback_tokens_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 005: Start Screen & Welcome Image Tables
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `start_screen_settings` (
    `id` TINYINT UNSIGNED NOT NULL,
    `image_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `default_image_file_id` VARCHAR(255) NULL,
    `current_image_file_id` VARCHAR(255) NULL,
    `updated_by` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `start_screen_settings` (`id`, `image_enabled`, `default_image_file_id`, `current_image_file_id`)
VALUES (1, 1, NULL, NULL);

CREATE TABLE IF NOT EXISTS `start_screen_locales` (
    `language_code` VARCHAR(10) NOT NULL,
    `title` VARCHAR(255) NULL,
    `description` TEXT NULL,
    `image_file_id` VARCHAR(255) NULL,
    `updated_by` BIGINT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`language_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `start_screen_locales` (`language_code`, `title`, `description`, `image_file_id`) VALUES
    ('ar', NULL, NULL, NULL),
    ('en', NULL, NULL, NULL),
    ('es', NULL, NULL, NULL),
    ('zh', NULL, NULL, NULL),
    ('ru', NULL, NULL, NULL);

CREATE TABLE IF NOT EXISTS `start_screen_buttons` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slot_key` VARCHAR(48) NOT NULL,
    `button_type` ENUM('callback','url') NOT NULL DEFAULT 'callback',
    `action_value` VARCHAR(512) NOT NULL,
    `labels_json` JSON NULL,
    `row_index` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_by` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_start_buttons_slot` (`slot_key`),
    KEY `idx_start_buttons_order` (`is_enabled`, `row_index`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `start_screen_buttons` (`slot_key`, `button_type`, `action_value`, `labels_json`, `row_index`, `sort_order`, `is_enabled`) VALUES
    ('groups',       'callback', 'm:groups:1', NULL, 0, 0, 1),
    ('protection',   'callback', 'm:prot:1',   NULL, 0, 1, 1),
    ('ai',           'callback', 'm:ai',       NULL, 1, 0, 1),
    ('users',        'callback', 'm:users:1',  NULL, 1, 1, 1),
    ('stats',        'callback', 'm:stats',    NULL, 2, 0, 1),
    ('lang',         'callback', 'm:lang',     NULL, 2, 1, 1),
    ('bot_settings', 'callback', 'm:bot',      NULL, 3, 0, 1),
    ('help',         'callback', 'm:help',     NULL, 3, 1, 1);

-- ---------------------------------------------------------------------------
-- 006: V3 Features (Profanity Exceptions, Mandatory Sub, Broadcasts, Auto-Replies, Dev Channel)
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `profanity_exceptions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NULL,
    `word` VARCHAR(191) NOT NULL,
    `normalized_word` VARCHAR(191) NOT NULL,
    `added_by` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_prof_exc_chat` (`chat_id`, `normalized_word`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mandatory_subscriptions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_type` ENUM('channel','group','website') NOT NULL DEFAULT 'channel',
    `chat_id` BIGINT NULL,
    `username` VARCHAR(100) NULL,
    `title` VARCHAR(160) NOT NULL,
    `url` VARCHAR(512) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 0,
    `bot_is_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `last_checked_at` DATETIME NULL,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `added_by` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_msub_chat_id` (`chat_id`),
    KEY `idx_msub_active` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `broadcast_jobs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_by` BIGINT NOT NULL,
    `target_scope` ENUM('all_users','selected_users','groups','all') NOT NULL DEFAULT 'all_users',
    `target_ids_json` JSON NULL,
    `content_type` ENUM('text','photo','video','document','forward') NOT NULL DEFAULT 'text',
    `text_content` TEXT NULL,
    `media_file_id` VARCHAR(255) NULL,
    `forward_from_chat_id` BIGINT NULL,
    `forward_message_id` BIGINT NULL,
    `status` ENUM('pending','scheduled','running','completed','cancelled','failed') NOT NULL DEFAULT 'pending',
    `scheduled_at` DATETIME NULL,
    `total_targets` INT UNSIGNED NOT NULL DEFAULT 0,
    `sent_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `last_offset` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `completed_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    KEY `idx_bc_status_sched` (`status`, `scheduled_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `broadcast_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `job_id` BIGINT UNSIGNED NOT NULL,
    `target_id` BIGINT NOT NULL,
    `status` ENUM('sent','failed') NOT NULL,
    `error_message` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_bc_logs_job` (`job_id`, `status`),
    CONSTRAINT `fk_bc_logs_job` FOREIGN KEY (`job_id`) REFERENCES `broadcast_jobs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_replies` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NULL,
    `trigger_text` VARCHAR(255) NOT NULL,
    `normalized_trigger` VARCHAR(255) NOT NULL,
    `match_type` ENUM('contains','exact','starts_with','regex') NOT NULL DEFAULT 'contains',
    `language_code` VARCHAR(10) NULL,
    `reply_mode` ENUM('reply','message') NOT NULL DEFAULT 'reply',
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `added_by` BIGINT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_auto_replies_chat` (`chat_id`, `is_enabled`, `language_code`),
    KEY `idx_auto_replies_norm` (`normalized_trigger`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_reply_responses` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `reply_id` BIGINT UNSIGNED NOT NULL,
    `response_text` TEXT NOT NULL,
    `language_code` VARCHAR(10) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_auto_reply_resp_parent` (`reply_id`, `language_code`),
    CONSTRAINT `fk_auto_reply_resp_parent` FOREIGN KEY (`reply_id`) REFERENCES `auto_replies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dev_channel_settings` (
    `id` TINYINT UNSIGNED NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `channel_username` VARCHAR(100) NULL,
    `channel_url` VARCHAR(512) NULL,
    `labels_json` JSON NULL,
    `show_on_start` TINYINT(1) NOT NULL DEFAULT 1,
    `show_on_help` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_by` BIGINT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `dev_channel_settings` (`id`, `is_enabled`, `channel_username`, `channel_url`, `labels_json`, `show_on_start`, `show_on_help`)
VALUES (1, 0, NULL, NULL, NULL, 1, 1);

INSERT IGNORE INTO `bot_settings` (`setting_key`, `setting_value`, `value_type`) VALUES
    ('mandatory_sub_enabled', '0', 'bool'),
    ('mandatory_sub_message_json', '{}', 'json'),
    ('global_auto_replies_enabled', '1', 'bool');

-- ---------------------------------------------------------------------------
-- 007: V4 Features (Social AI Interaction Settings)
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `social_ai_settings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `chat_id` BIGINT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `auto_greetings` TINYINT(1) NOT NULL DEFAULT 1,
    `reply_greetings` TINYINT(1) NOT NULL DEFAULT 1,
    `reply_questions` TINYINT(1) NOT NULL DEFAULT 0,
    `frequency_pct` TINYINT UNSIGNED NOT NULL DEFAULT 60,
    `cooldown_user_sec` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    `cooldown_group_sec` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `max_per_hour` SMALLINT UNSIGNED NOT NULL DEFAULT 20,
    `allowed_langs_json` JSON NULL,
    `exempt_users_json` JSON NULL,
    `quiet_mode` TINYINT(1) NOT NULL DEFAULT 0,
    `personality` VARCHAR(500) NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_social_ai_chat` (`chat_id`),
    CONSTRAINT `fk_social_ai_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
