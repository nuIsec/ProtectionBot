<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;

final class UserRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly string $defaultLang = 'ar'
    ) {}

    /**
     * @param array<string, mixed> $tgUser
     */
    public function upsertFromTelegram(array $tgUser): void
    {
        $telegramId = (int) ($tgUser['id'] ?? 0);
        if ($telegramId <= 0) {
            return;
        }
        $username = isset($tgUser['username']) ? substr((string) $tgUser['username'], 0, 64) : null;
        $firstName = substr((string) ($tgUser['first_name'] ?? ''), 0, 255);
        $lastName = isset($tgUser['last_name']) ? substr((string) $tgUser['last_name'], 0, 255) : null;
        $isBot = !empty($tgUser['is_bot']) ? 1 : 0;

        $this->db->execute(
            'INSERT INTO `users` (`telegram_id`, `username`, `first_name`, `last_name`, `language_code`, `is_bot`)
             VALUES (:tid, :uname, :fname, :lname, :lang, :bot)
             ON DUPLICATE KEY UPDATE
                `username` = VALUES(`username`),
                `first_name` = VALUES(`first_name`),
                `last_name` = VALUES(`last_name`),
                `is_bot` = VALUES(`is_bot`),
                `last_seen_at` = CURRENT_TIMESTAMP',
            [
                ':tid' => $telegramId,
                ':uname' => $username,
                ':fname' => $firstName,
                ':lname' => $lastName,
                ':lang' => $this->defaultLang,
                ':bot' => $isBot,
            ]
        );
    }

    /** @return array<string, mixed>|null */
    public function findByTelegramId(int $telegramId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `users` WHERE `telegram_id` = :tid', [':tid' => $telegramId]);
    }

    /** @return array<string, mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $clean = ltrim(trim($username), '@');
        if ($clean === '') {
            return null;
        }
        return $this->db->fetchOne('SELECT * FROM `users` WHERE LOWER(`username`) = LOWER(:u) LIMIT 1', [':u' => $clean]);
    }

    public function getLanguage(int $telegramId): string
    {
        $val = $this->db->fetchColumn('SELECT `language_code` FROM `users` WHERE `telegram_id` = :tid', [':tid' => $telegramId]);
        return is_string($val) && $val !== '' ? $val : $this->defaultLang;
    }

    public function setLanguage(int $telegramId, string $languageCode): void
    {
        $this->db->execute(
            'UPDATE `users` SET `language_code` = :lang WHERE `telegram_id` = :tid',
            [':lang' => $languageCode, ':tid' => $telegramId]
        );
    }

    public function countAll(): int
    {
        return (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `users` WHERE `is_bot` = 0') ?? 0);
    }
}
