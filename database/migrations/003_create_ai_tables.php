<?php

declare(strict_types=1);

use App\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        // 1. AI Providers catalog
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $db->execute(
            "INSERT IGNORE INTO `ai_providers` (`slug`, `display_name`, `base_url`, `is_enabled`) VALUES
            ('gemini', 'Google Gemini', 'https://generativelanguage.googleapis.com/v1beta', 1),
            ('groq', 'Groq', 'https://api.groq.com/openai/v1', 1),
            ('openrouter', 'OpenRouter', 'https://openrouter.ai/api/v1', 1)"
        );

        // 2. User-owned encrypted AI API keys (multiple keys per provider per user)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 3. Per-group AI settings (personality, rules, strictness, moderation categories)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 4. AI group assignments (links group to authorized key owner / provider / model)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 5. AI permissions (explicit allowlist of users authorized to invoke AI in a group)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 6. AI moderation logs
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 7. Escalated low-confidence AI cases awaiting admin review
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    },
];
