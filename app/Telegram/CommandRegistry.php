<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Database\Connection;
use App\Languages\Translator;

/**
 * Synchronized Telegram Bot Command Registry.
 *
 * Uses Telegram's official setMyCommands with strict scopes & localized descriptions:
 *  - Group chats (all_group_chats & all_chat_administrators): cleared ([]) to keep groups silent.
 *  - Ordinary private users (all_private_chats): public commands only (/start, /help).
 *  - Authorized admins (per-user chat scope): includes /admin in their saved language.
 *
 * Registering commands never grants authorization — server handlers always verify permissions.
 */
final class CommandRegistry
{
    /** Public commands shown to all private chat users */
    public const PUBLIC_COMMANDS = ['start', 'help'];

    /** Admin commands shown ONLY in private chats of authorized administrators */
    public const ADMIN_COMMANDS = ['start', 'admin', 'help'];

    public function __construct(
        private readonly BotClient $bot,
        private readonly Translator $translator,
        private readonly ?Connection $db = null,
        private readonly array $superAdminIds = []
    ) {}

    /**
     * Build Telegram BotCommand list for a given language and permission level.
     *
     * @return list<array{command: string, description: string}>
     */
    public function buildCommands(string $lang, bool $isAdmin): array
    {
        $code = $this->translator->normalizeLang($lang);
        $names = $isAdmin ? self::ADMIN_COMMANDS : self::PUBLIC_COMMANDS;
        $commands = [];

        foreach ($names as $cmd) {
            $desc = mb_substr(trim($this->translator->get("cmd.{$cmd}", $code)), 0, 256, 'UTF-8');
            if ($desc === '' || $desc === "cmd.{$cmd}") {
                continue;
            }
            $commands[] = [
                'command' => $cmd,
                'description' => $desc,
            ];
        }

        return $commands;
    }

    /**
     * Idempotently registers all scoped & localized Telegram command menus.
     * Safe to re-run whenever `php webhook.php` executes.
     *
     * @return array{groups_cleared: bool, public_locales: int, admin_chats: int}
     */
    public function registerAll(string $defaultLang = 'ar'): array
    {
        $summary = [
            'groups_cleared' => false,
            'public_locales' => 0,
            'admin_chats' => 0,
        ];

        // 1. Keep group command menus completely empty so groups stay clean
        $g1 = $this->bot->setMyCommands([], ['type' => 'all_group_chats']);
        $g2 = $this->bot->setMyCommands([], ['type' => 'all_chat_administrators']);
        $summary['groups_cleared'] = (($g1['ok'] ?? false) === true) && (($g2['ok'] ?? false) === true);

        // 2. Register default fallback public commands (Arabic default, empty language_code)
        $defaultPub = $this->buildCommands($defaultLang, false);
        $this->bot->setMyCommands($defaultPub, ['type' => 'all_private_chats']);
        $this->bot->setMyCommands($defaultPub, ['type' => 'default']);

        // 3. Register localized public commands for all 5 supported languages
        foreach (Translator::SUPPORTED as $lang) {
            $res = $this->bot->setMyCommands(
                $this->buildCommands($lang, false),
                ['type' => 'all_private_chats'],
                $lang
            );
            if (($res['ok'] ?? false) === true) {
                $summary['public_locales']++;
            }
        }

        // 4. Register admin commands strictly in private chat scope for authorized administrators
        $adminIds = $this->collectAuthorizedAdminIds();
        foreach ($adminIds as $adminId) {
            $lang = $this->resolveAdminSavedLanguage($adminId, $defaultLang);
            $res = $this->syncForPrivateUser($adminId, $lang, true);
            if (($res['ok'] ?? false) === true) {
                $summary['admin_chats']++;
            }
        }

        return $summary;
    }

    /**
     * Updates a specific user's private Telegram command menu in their saved language.
     * Call after language changes or role updates so the native menu stays strictly synchronized.
     *
     * @return array<string, mixed>
     */
    public function syncForPrivateUser(int $userId, string $savedLang, bool $isAuthorizedAdmin): array
    {
        if ($userId <= 0) {
            return ['ok' => false];
        }
        $commands = $this->buildCommands($savedLang, $isAuthorizedAdmin);
        return $this->bot->setMyCommands(
            $commands,
            ['type' => 'chat', 'chat_id' => $userId]
        );
    }

    /**
     * Collects deduplicated numeric Telegram IDs of global super admins, group admins, and configurable moderators.
     *
     * @return list<int>
     */
    private function collectAuthorizedAdminIds(): array
    {
        $ids = [];
        foreach ($this->superAdminIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = true;
            }
        }

        if ($this->db instanceof Connection) {
            try {
                $rows = $this->db->fetchAll('SELECT `telegram_id` FROM `users` WHERE `is_global_admin` = 1 OR `is_owner` = 1');
                foreach ($rows as $row) {
                    $id = (int) ($row['telegram_id'] ?? 0);
                    if ($id > 0) {
                        $ids[$id] = true;
                    }
                }
                $groupAdmins = $this->db->fetchAll('SELECT DISTINCT `user_id` FROM `group_admins`');
                foreach ($groupAdmins as $row) {
                    $id = (int) ($row['user_id'] ?? 0);
                    if ($id > 0) {
                        $ids[$id] = true;
                    }
                }
                $mods = $this->db->fetchAll('SELECT DISTINCT `user_id` FROM `group_moderators` WHERE `can_configure` = 1');
                foreach ($mods as $row) {
                    $id = (int) ($row['user_id'] ?? 0);
                    if ($id > 0) {
                        $ids[$id] = true;
                    }
                }
            } catch (\Throwable) {
                // DB may not yet be migrated during initial setup; superAdminIds from .env still register.
            }
        }

        return array_keys($ids);
    }

    private function resolveAdminSavedLanguage(int $userId, string $defaultLang): string
    {
        if (!$this->db instanceof Connection) {
            return $this->translator->normalizeLang($defaultLang);
        }
        try {
            $val = $this->db->fetchColumn('SELECT `language_code` FROM `users` WHERE `telegram_id` = :tid', [':tid' => $userId]);
            if (is_string($val) && $val !== '') {
                return $this->translator->normalizeLang($val);
            }
        } catch (\Throwable) {
            // Fall back safely to default language
        }
        return $this->translator->normalizeLang($defaultLang);
    }
}
