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

        // 1. Users table extensions (bot-level ban & active tracking)
        $addColumnIfMissing('users', 'is_bot_banned', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumnIfMissing('users', 'banned_reason', 'VARCHAR(255) NULL');
        $addColumnIfMissing('users', 'last_private_at', 'DATETIME NULL');

        // 2. CAPTCHA atomic active-challenge lock (prevents duplicate CAPTCHAs per chat+user)
        $addColumnIfMissing('captcha_challenges', 'active_key', 'VARCHAR(64) NULL');
        // Backfill: clear stale/non-pending locks and deduplicate any existing pending rows before adding UNIQUE key
        $db->execute("UPDATE `captcha_challenges` SET `active_key` = NULL WHERE `status` <> 'pending'");
        $db->execute(
            "UPDATE `captcha_challenges` c
             JOIN (
                 SELECT `chat_id`, `user_id`, MAX(`id`) AS keep_id
                 FROM `captcha_challenges`
                 WHERE `status` = 'pending'
                 GROUP BY `chat_id`, `user_id`
             ) k ON k.chat_id = c.chat_id AND k.user_id = c.user_id
             SET c.`status` = 'expired', c.`active_key` = NULL, c.`resolved_at` = UTC_TIMESTAMP()
             WHERE c.`status` = 'pending' AND c.`id` <> k.keep_id"
        );
        $db->execute(
            "UPDATE `captcha_challenges`
             SET `active_key` = CONCAT(`chat_id`, ':', `user_id`)
             WHERE `status` = 'pending' AND `active_key` IS NULL"
        );
        $addIndexIfMissing('captcha_challenges', 'uq_captcha_active_key', 'UNIQUE KEY `uq_captcha_active_key` (`active_key`)');

        // 3. Profanity allowlist exceptions (per-group or global when chat_id IS NULL)
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `profanity_exceptions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `chat_id` BIGINT NULL,
                `word` VARCHAR(191) NOT NULL,
                `normalized_word` VARCHAR(191) NOT NULL,
                `added_by` BIGINT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_prof_exc_chat` (`chat_id`, `normalized_word`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 4. Mandatory subscription sources (channels, groups, website links)
        $db->execute(<<<'SQL'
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
                KEY `idx_msub_active` (`is_active`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 5. Broadcast jobs & per-target delivery logs
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 6. Multilingual automatic replies & response pools
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `auto_reply_responses` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `reply_id` BIGINT UNSIGNED NOT NULL,
                `response_text` TEXT NOT NULL,
                `language_code` VARCHAR(10) NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_auto_reply_resp_parent` (`reply_id`, `language_code`),
                CONSTRAINT `fk_auto_reply_resp_parent` FOREIGN KEY (`reply_id`) REFERENCES `auto_replies` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // 7. Development / Updates channel settings (singleton id = 1)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $db->execute(
            "INSERT IGNORE INTO `dev_channel_settings` (`id`, `is_enabled`, `channel_username`, `channel_url`, `labels_json`, `show_on_start`, `show_on_help`)
             VALUES (1, 0, NULL, NULL, NULL, 1, 1)"
        );

        // 8. Default V3 global bot settings
        $db->execute(
            "INSERT IGNORE INTO `bot_settings` (`setting_key`, `setting_value`, `value_type`) VALUES
            ('mandatory_sub_enabled', '0', 'bool'),
            ('mandatory_sub_message_json', '{}', 'json'),
            ('global_auto_replies_enabled', '1', 'bool')"
        );

        // 9. Seed starter multilingual auto-replies idempotently (original, polite phrases)
        $existingGlobal = (int) ($db->fetchColumn('SELECT COUNT(*) FROM `auto_replies` WHERE `chat_id` IS NULL') ?? 0);
        if ($existingGlobal === 0) {
            $seeds = [
                [
                    'trigger' => 'السلام عليكم',
                    'norm' => 'السلام عليكم',
                    'match' => 'contains',
                    'lang' => 'ar',
                    'responses' => [
                        'وعليكم السلام ورحمة الله وبركاته 🌿 أهلاً وسهلاً بك!',
                        'وعليكم السلام! نورت المجموعة ✨',
                        'أهلاً بك، وعليكم السلام ورحمة الله 🤍',
                    ],
                ],
                [
                    'trigger' => 'صباح الخير',
                    'norm' => 'صباح الخير',
                    'match' => 'contains',
                    'lang' => 'ar',
                    'responses' => [
                        'صباح النور والسرور ☀️ يوم سعيد لك!',
                        'صباح الورد! أتمنى لك يوماً مليئاً بالخير 🌼',
                    ],
                ],
                [
                    'trigger' => 'hello',
                    'norm' => 'hello',
                    'match' => 'exact',
                    'lang' => 'en',
                    'responses' => [
                        'Hey there! Welcome to the group 👋',
                        'Hello! Hope you are having a great day 😊',
                        'Hi! Glad to see you here ✨',
                    ],
                ],
                [
                    'trigger' => 'good morning',
                    'norm' => 'good morning',
                    'match' => 'contains',
                    'lang' => 'en',
                    'responses' => [
                        'Good morning! Wishing you a productive day ☀️',
                        'Morning! Hope your day starts off great ☕',
                    ],
                ],
                [
                    'trigger' => 'hola',
                    'norm' => 'hola',
                    'match' => 'exact',
                    'lang' => 'es',
                    'responses' => [
                        '¡Hola! Qué gusto verte por aquí 👋',
                        '¡Hola! Espero que tengas un excelente día 😊',
                    ],
                ],
                [
                    'trigger' => '你好',
                    'norm' => '你好',
                    'match' => 'exact',
                    'lang' => 'zh',
                    'responses' => [
                        '你好！欢迎来到群组 👋',
                        '嗨！祝你今天开心 😊',
                    ],
                ],
                [
                    'trigger' => 'привет',
                    'norm' => 'привет',
                    'match' => 'exact',
                    'lang' => 'ru',
                    'responses' => [
                        'Привет! Рады видеть тебя в группе 👋',
                        'Привет! Хорошего тебе дня 😊',
                    ],
                ],
            ];

            foreach ($seeds as $seed) {
                $db->execute(
                    'INSERT INTO `auto_replies` (`chat_id`, `trigger_text`, `normalized_trigger`, `match_type`, `language_code`, `reply_mode`, `is_enabled`)
                     VALUES (NULL, :tr, :norm, :mt, :lang, "reply", 1)',
                    [
                        ':tr' => $seed['trigger'],
                        ':norm' => $seed['norm'],
                        ':mt' => $seed['match'],
                        ':lang' => $seed['lang'],
                    ]
                );
                $replyId = $db->lastInsertId();
                foreach ($seed['responses'] as $resp) {
                    $db->execute(
                        'INSERT INTO `auto_reply_responses` (`reply_id`, `response_text`, `language_code`)
                         VALUES (:rid, :txt, :lang)',
                        [':rid' => $replyId, ':txt' => $resp, ':lang' => $seed['lang']]
                    );
                }
            }
        }
    },
];
