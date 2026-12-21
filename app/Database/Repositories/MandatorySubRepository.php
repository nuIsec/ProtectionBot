<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;
use App\Security\InputSanitizer;

final class MandatorySubRepository
{
    public function __construct(private readonly Connection $db) {}

    /** @return list<array<string, mixed>> */
    public function listAll(): array
    {
        return $this->db->fetchAll('SELECT * FROM `mandatory_subscriptions` ORDER BY `sort_order` ASC, `id` ASC');
    }

    /** @return list<array<string, mixed>> */
    public function listActive(): array
    {
        return $this->db->fetchAll('SELECT * FROM `mandatory_subscriptions` WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC');
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `mandatory_subscriptions` WHERE `id` = :id', [':id' => $id]);
    }

    public function addSource(
        string $sourceType,
        ?int $chatId,
        ?string $username,
        string $title,
        string $url,
        int $addedBy,
        bool $botIsAdmin = false,
        bool $isActive = false
    ): ?int {
        if (!in_array($sourceType, ['channel', 'group', 'website'], true)) {
            return null;
        }
        $cleanTitle = InputSanitizer::cleanText($title, 150);
        $cleanUrl = trim($url);
        if ($cleanTitle === '' || !InputSanitizer::isSafeHttpUrl($cleanUrl)) {
            return null;
        }
        $cleanUser = $username !== null ? ltrim(substr(trim($username), 0, 99), '@') : null;
        if ($cleanUser === '') {
            $cleanUser = null;
        }

        $maxSort = (int) ($this->db->fetchColumn('SELECT COALESCE(MAX(`sort_order`), 0) FROM `mandatory_subscriptions`') ?? 0);

        $this->db->execute(
            'INSERT INTO `mandatory_subscriptions`
                (`source_type`, `chat_id`, `username`, `title`, `url`, `is_active`, `bot_is_admin`, `last_checked_at`, `sort_order`, `added_by`)
             VALUES (:st, :cid, :uname, :title, :url, :act, :adm, UTC_TIMESTAMP(), :ord, :by)',
            [
                ':st' => $sourceType,
                ':cid' => $chatId,
                ':uname' => $cleanUser,
                ':title' => $cleanTitle,
                ':url' => $cleanUrl,
                ':act' => $isActive ? 1 : 0,
                ':adm' => $botIsAdmin ? 1 : 0,
                ':ord' => $maxSort + 1,
                ':by' => $addedBy,
            ]
        );
        return $this->db->lastInsertId();
    }

    public function setActive(int $id, bool $active, ?bool $botIsAdmin = null): void
    {
        if ($botIsAdmin !== null) {
            $this->db->execute(
                'UPDATE `mandatory_subscriptions` SET `is_active` = :act, `bot_is_admin` = :adm, `last_checked_at` = UTC_TIMESTAMP() WHERE `id` = :id',
                [':act' => $active ? 1 : 0, ':adm' => $botIsAdmin ? 1 : 0, ':id' => $id]
            );
            return;
        }
        $this->db->execute(
            'UPDATE `mandatory_subscriptions` SET `is_active` = :act WHERE `id` = :id',
            [':act' => $active ? 1 : 0, ':id' => $id]
        );
    }

    public function updateBotAdminStatus(int $id, bool $botIsAdmin): void
    {
        $this->db->execute(
            'UPDATE `mandatory_subscriptions` SET `bot_is_admin` = :adm, `last_checked_at` = UTC_TIMESTAMP() WHERE `id` = :id',
            [':adm' => $botIsAdmin ? 1 : 0, ':id' => $id]
        );
    }

    public function remove(int $id): void
    {
        $this->db->execute('DELETE FROM `mandatory_subscriptions` WHERE `id` = :id', [':id' => $id]);
    }
}
