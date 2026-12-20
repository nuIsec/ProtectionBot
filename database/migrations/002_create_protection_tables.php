<?php

declare(strict_types=1);

use App\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        // 1. Modular protection settings per group (normalized columns per protection category)
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `protection_settings` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,

                -- Anti-Spam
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

                -- Anti-Flood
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

                -- Anti-Raid
                `antiraid_enabled` TINYINT(1) NOT NULL DEFAULT 0,
                `antiraid_join_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 8,
                `antiraid_window_seconds` SMALLINT UNSIGNED NOT NULL DEFAULT 30,
                `antiraid_suspicious_pattern` TINYINT(1) NOT NULL DEFAULT 1,
                `antiraid_action` ENUM('captcha_escalate','restrict_joins','lockdown','kick_new') NOT NULL DEFAULT 'captcha_escalate',
                `antiraid_recovery_minutes` INT UNSIGNED NOT NULL DEFAULT 15,
                `antiraid_active` TINYINT(1) NOT NULL DEFAULT 0,
                `antiraid_active_until` DATETIME NULL,

                -- Link Protection
                `links_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `links_block_external` TINYINT(1) NOT NULL DEFAULT 1,
                `links_block_tg_invite` TINYINT(1) NOT NULL DEFAULT 1,
                `links_block_tg_channel` TINYINT(1) NOT NULL DEFAULT 1,
                `links_block_tg_group` TINYINT(1) NOT NULL DEFAULT 1,
                `links_block_shorteners` TINYINT(1) NOT NULL DEFAULT 1,
                `links_check_redirects` TINYINT(1) NOT NULL DEFAULT 0,
                `links_action` ENUM('delete','warn','mute','kick','ban') NOT NULL DEFAULT 'delete',
                `links_mute_minutes` INT UNSIGNED NOT NULL DEFAULT 30,

                -- Media Protection (independent per media type)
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

                -- Profanity Protection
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

                -- Account Protection
                `account_enabled` TINYINT(1) NOT NULL DEFAULT 0,
                `account_require_username` TINYINT(1) NOT NULL DEFAULT 0,
                `account_block_bots` TINYINT(1) NOT NULL DEFAULT 1,
                `account_block_unauth_invites` TINYINT(1) NOT NULL DEFAULT 0,
                `account_block_rtl_override` TINYINT(1) NOT NULL DEFAULT 1,
                `account_block_suspicious_names` TINYINT(1) NOT NULL DEFAULT 1,
                `account_block_impersonation` TINYINT(1) NOT NULL DEFAULT 0,
                `account_action` ENUM('delete','warn','mute','kick') NOT NULL DEFAULT 'warn',

                -- Permissions / Forwarding / Mentions / Advanced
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 2. CAPTCHA settings
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 3. Active CAPTCHA challenges
        $db->execute(<<<'SQL'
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
                `expires_at` DATETIME NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `resolved_at` DATETIME NULL,
                PRIMARY KEY (`id`),
                KEY `idx_captcha_pending` (`chat_id`, `user_id`, `status`),
                KEY `idx_captcha_expiry` (`status`, `expires_at`),
                CONSTRAINT `fk_captcha_challenges_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 4. Banned words (per group or global when chat_id IS NULL)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 5. Allowed domains
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `allowed_domains` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `domain` VARCHAR(255) NOT NULL,
                `added_by` BIGINT NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_allowed_domains` (`chat_id`, `domain`),
                CONSTRAINT `fk_allowed_domains_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 6. Blocked domains
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `blocked_domains` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `domain` VARCHAR(255) NOT NULL,
                `added_by` BIGINT NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_blocked_domains` (`chat_id`, `domain`),
                CONSTRAINT `fk_blocked_domains_chat` FOREIGN KEY (`chat_id`) REFERENCES `groups` (`chat_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 7. Custom auto-moderation rules
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 8. Sliding-window tracker (anti-flood, anti-spam duplicate, anti-raid mass joins)
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `flood_tracker` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NOT NULL,
                `user_id` BIGINT NOT NULL,
                `event_type` ENUM('message','media','forward','join','duplicate') NOT NULL,
                `fingerprint` VARCHAR(64) NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_flood_lookup` (`chat_id`, `user_id`, `event_type`, `created_at`),
                KEY `idx_flood_raid` (`chat_id`, `event_type`, `created_at`),
                KEY `idx_flood_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    },
];
