<?php

declare(strict_types=1);

use App\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        // 1. Moderation actions history
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 2. User warnings
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 3. User mutes (temporary & permanent, accurate expiration from issue timestamp)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 4. User bans
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 5. Message logs (privacy-respecting metadata & event tracking)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 6. Audit logs (admin actions, config changes, security events - zero secrets)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 7. Webhook logs & idempotency guard
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 8. Scheduled tasks (mute/ban expiry, captcha timeout, welcome cleanup, anti-raid recovery)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 9. Rate limits
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `rate_limits` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `bucket_key` VARCHAR(160) NOT NULL,
                `hits` INT UNSIGNED NOT NULL DEFAULT 1,
                `window_start` INT UNSIGNED NOT NULL,
                `expires_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_rate_limits_bucket` (`bucket_key`),
                KEY `idx_rate_limits_exp` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 10. Private conversation state & pending confirmation tokens
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 11. Pending callback confirmation tokens (replay & ownership protection)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
    },
];
