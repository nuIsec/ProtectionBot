<?php

declare(strict_types=1);

use App\Database\Connection;

return [
    'up' => static function (Connection $db): void {
        // 1. Global /start welcome screen settings (singleton row id = 1)
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `start_screen_settings` (
                `id` TINYINT UNSIGNED NOT NULL,
                `image_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `default_image_file_id` VARCHAR(255) NULL,
                `current_image_file_id` VARCHAR(255) NULL,
                `updated_by` BIGINT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $db->execute(
            'INSERT IGNORE INTO `start_screen_settings` (`id`, `image_enabled`, `default_image_file_id`, `current_image_file_id`)
             VALUES (1, 1, NULL, NULL)'
        );

        // 2. Per-language welcome screen titles, descriptions, and optional language-specific image overrides
        $db->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `start_screen_locales` (
                `language_code` VARCHAR(10) NOT NULL,
                `title` VARCHAR(255) NULL,
                `description` TEXT NULL,
                `image_file_id` VARCHAR(255) NULL,
                `updated_by` BIGINT NULL,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`language_code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $db->execute(
            "INSERT IGNORE INTO `start_screen_locales` (`language_code`, `title`, `description`, `image_file_id`) VALUES
            ('ar', NULL, NULL, NULL),
            ('en', NULL, NULL, NULL),
            ('es', NULL, NULL, NULL),
            ('zh', NULL, NULL, NULL),
            ('ru', NULL, NULL, NULL)"
        );

        // 3. Configurable /start screen inline buttons (supports built-in callback buttons & custom URL buttons)
        $db->execute(<<<'SQL'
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // Seed default main-menu button layout (labels fall back cleanly to translation packs when labels_json is NULL)
        $db->execute(
            "INSERT IGNORE INTO `start_screen_buttons` (`slot_key`, `button_type`, `action_value`, `labels_json`, `row_index`, `sort_order`, `is_enabled`) VALUES
            ('groups',       'callback', 'm:groups:1', NULL, 0, 0, 1),
            ('protection',   'callback', 'm:prot:1',   NULL, 0, 1, 1),
            ('ai',           'callback', 'm:ai',       NULL, 1, 0, 1),
            ('users',        'callback', 'm:users:1',  NULL, 1, 1, 1),
            ('stats',        'callback', 'm:stats',    NULL, 2, 0, 1),
            ('lang',         'callback', 'm:lang',     NULL, 2, 1, 1),
            ('bot_settings', 'callback', 'm:bot',      NULL, 3, 0, 1),
            ('help',         'callback', 'm:help',     NULL, 3, 1, 1)"
        );
    },
];
