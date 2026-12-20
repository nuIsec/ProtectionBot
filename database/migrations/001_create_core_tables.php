<?php

declare(strict_types=1);

use App\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        // 1. Bot global settings
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 2. Users
        $db->execute(<<<'SQL'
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
                `first_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_users_telegram_id` (`telegram_id`),
                KEY `idx_users_username` (`username`),
                KEY `idx_users_lang` (`language_code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 3. Groups
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 4. Group settings (general per-group behavior)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 5. Group admins (synced from real Telegram getChatAdministrators / getChatMember)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 6. Group moderators (bot-level authorized moderators with granular perms)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 7. User exemptions (trusted/exempted users per group)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 8. Translations overrides table (file translations are primary, DB allows runtime overrides)
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `translations` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `language_code` VARCHAR(10) NOT NULL,
                `trans_key` VARCHAR(150) NOT NULL,
                `trans_value` TEXT NOT NULL,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_translations_lang_key` (`language_code`, `trans_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 9. Welcome settings
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `welcome_settings` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `message_template` TEXT NULL,
                `templates_json` JSON NULL,
                `buttons_json` JSON NULL,
                `media_type` ENUM('none','photo','video','animation','document') NOT NULL DEFAULT 'none',
                `media_file_id` VARCHAR(255) NULL,
                `delete_previous` TINYINT(1) NOT NULL DEFAULT 1,
                `last_welcome_message_id` BIGINT NULL,
                `auto_delete_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
                `integrate_captcha` TINYINT(1) NOT NULL DEFAULT 1,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_welcome_settings_chat` (`chat_id`),
                CONSTRAINT `fk_welcome_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 10. Goodbye settings
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `goodbye_settings` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
                `message_template` TEXT NULL,
                `templates_json` JSON NULL,
                `buttons_json` JSON NULL,
                `media_type` ENUM('none','photo','video','animation','document') NOT NULL DEFAULT 'none',
                `media_file_id` VARCHAR(255) NULL,
                `auto_delete_seconds` INT UNSIGNED NOT NULL DEFAULT 60,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_goodbye_settings_chat` (`chat_id`),
                CONSTRAINT `fk_goodbye_settings_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // Seed default bot settings
        $db->execute(
            "INSERT IGNORE INTO `bot_settings` (`setting_key`, `setting_value`, `value_type`) VALUES
            ('default_language', 'ar', 'string'),
            ('maintenance_mode', '0', 'bool'),
            ('allow_public_groups', '1', 'bool'),
            ('global_ai_enabled', '1', 'bool')"
        );
    },
];
