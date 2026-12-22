<?php

declare(strict_types=1);

use App\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        $addColumnIfMissing = static function (string $table, string $column, string $definition) use ($db): void {
            $exists = (int) ($db->fetchColumn(
                'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col',
                [':tbl' => $table, ':col' => $column]
            ) ?? 0);
            if ($exists === 0) {
                $db->execute("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        };

        $addIndexIfMissing = static function (string $table, string $indexName, string $indexSql) use ($db): void {
            $exists = (int) ($db->fetchColumn(
                'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND INDEX_NAME = :idx',
                [':tbl' => $table, ':idx' => $indexName]
            ) ?? 0);
            if ($exists === 0) {
                $db->execute("ALTER TABLE `{$table}` ADD {$indexSql}");
            }
        };

        // 1. Separate delete-target setting for reply-based AI moderation commands (default ON)
        $addColumnIfMissing('group_settings', 'delete_target_on_ai_command', 'TINYINT(1) NOT NULL DEFAULT 1');

        // 2. Deduplicate mandatory_subscriptions by non-null chat_id and enforce uniqueness
        $db->execute(
            'DELETE m1 FROM `mandatory_subscriptions` m1
             INNER JOIN `mandatory_subscriptions` m2
                ON m1.`chat_id` IS NOT NULL
               AND m1.`chat_id` = m2.`chat_id`
               AND m1.`id` > m2.`id`'
        );
        $addIndexIfMissing('mandatory_subscriptions', 'uq_msub_chat_id', 'UNIQUE KEY `uq_msub_chat_id` (`chat_id`)');

        // 3. Welcome & Goodbye multiple variations + sticker media support
        $addColumnIfMissing('welcome_settings', 'variations_json', 'JSON NULL');
        $addColumnIfMissing('goodbye_settings', 'variations_json', 'JSON NULL');

        $welMediaType = (string) ($db->fetchColumn(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'welcome_settings' AND COLUMN_NAME = 'media_type'"
        ) ?? '');
        if ($welMediaType !== '' && !str_contains($welMediaType, 'sticker')) {
            $db->execute("ALTER TABLE `welcome_settings` MODIFY COLUMN `media_type` ENUM('none','photo','video','animation','document','sticker') NOT NULL DEFAULT 'none'");
        }

        $gbMediaType = (string) ($db->fetchColumn(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'goodbye_settings' AND COLUMN_NAME = 'media_type'"
        ) ?? '');
        if ($gbMediaType !== '' && !str_contains($gbMediaType, 'sticker')) {
            $db->execute("ALTER TABLE `goodbye_settings` MODIFY COLUMN `media_type` ENUM('none','photo','video','animation','document','sticker') NOT NULL DEFAULT 'none'");
        }

        // 4. Per-group Social AI Interaction settings
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // Backfill default social_ai_settings rows for existing groups
        $db->execute(
            'INSERT IGNORE INTO `social_ai_settings` (`chat_id`)
             SELECT `chat_id` FROM `groups`'
        );

        // 5. Extend flood_tracker.event_type ENUM? Use VARCHAR(32) for zero-friction event tracking
        //    (join_dedup, leave_dedup, social_user, social_group, social_hour, etc.)
        $ftType = (string) ($db->fetchColumn(
            "SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'flood_tracker' AND COLUMN_NAME = 'event_type'"
        ) ?? '');
        if (strtolower($ftType) === 'enum') {
            $db->execute("ALTER TABLE `flood_tracker` MODIFY COLUMN `event_type` VARCHAR(32) NOT NULL");
        }
    },
];
