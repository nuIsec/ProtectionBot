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

    public function touchLastPrivate(int $telegramId): void
    {
        $this->db->execute('UPDATE `users` SET `last_private_at` = UTC_TIMESTAMP() WHERE `telegram_id` = :tid', [':tid' => $telegramId]);
    }

    public function isBotBanned(int $telegramId): bool
    {
        $val = $this->db->fetchColumn('SELECT `is_bot_banned` FROM `users` WHERE `telegram_id` = :tid', [':tid' => $telegramId]);
        return (int) ($val ?? 0) === 1;
    }

    public function setBotBanned(int $telegramId, bool $banned, ?string $reason = null): void
    {
        $this->db->execute(
            'UPDATE `users` SET `is_bot_banned` = :b, `banned_reason` = :r WHERE `telegram_id` = :tid',
            [':b' => $banned ? 1 : 0, ':r' => $banned && $reason !== null ? substr($reason, 0, 250) : null, ':tid' => $telegramId]
        );
    }

    public function setGlobalAdmin(int $telegramId, bool $isAdmin): void
    {
        $this->db->execute(
            'UPDATE `users` SET `is_global_admin` = :a WHERE `telegram_id` = :tid',
            [':a' => $isAdmin ? 1 : 0, ':tid' => $telegramId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function listGlobalAdmins(): array
    {
        return $this->db->fetchAll('SELECT * FROM `users` WHERE `is_global_admin` = 1 ORDER BY `id` ASC');
    }

    /** @return list<array<string, mixed>> */
    public function listBannedUsers(int $limit = 15): array
    {
        return $this->db->fetchAll("SELECT * FROM `users` WHERE `is_bot_banned` = 1 ORDER BY `updated_at` DESC LIMIT {$limit}");
    }
}
