<?php

declare(strict_types=1);

namespace App\Admin;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\StatsRepository;
use App\Languages\Translator;
use App\Security\Authorization;
use App\Security\InputSanitizer;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Telegram-native Group Management & Modular Protection Center.
 * Every protection category has its own compact, independent configuration screen.
 */
final class GroupPanel
{
    public function __construct(
        private readonly AdminPanel $adminPanel,
        private readonly GroupRepository $groupRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly StatsRepository $statsRepo,
        private readonly Authorization $auth,
        private readonly Translator $translator
    ) {}

    public function showGroupsList(int $userId, int $chatId, ?int $messageId, string $lang, int $page = 1, string $targetMode = 'hub'): void
    {
        $isSuper = $this->auth->isSuperAdmin($userId);
        $perPage = 8;
        $total = $this->groupRepo->countAccessibleGroups($userId, $isSuper);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $totalPages));
        $groups = $this->groupRepo->listAccessibleGroups($userId, $isSuper, $page, $perPage);

        if ($groups === []) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->adminPanel->render($chatId, $messageId, $this->translator->get('groups.empty', $lang), $kb, $lang);
            return;
        }

        $kb = Keyboard::make();
        $suffix = match ($targetMode) {
            'prot' => 'prot',
            'users' => 'usr',
            'ai' => 'ai',
            default => 'hub',
        };
        foreach ($groups as $g) {
            $gid = (int) $g['chat_id'];
            $title = mb_substr((string) $g['title'], 0, 32, 'UTF-8');
            $kb->row([Keyboard::btn("👥 {$title}", "g:{$gid}:{$suffix}")]);
        }

        $pagPrefix = match ($targetMode) {
            'prot' => 'm:prot',
            'users' => 'm:users',
            'ai' => 'ai:grp',
            default => 'm:groups',
        };
        $kb->pagination($page, $totalPages, $pagPrefix, $this->translator->get('common.prev', $lang), $this->translator->get('common.next', $lang));
        $kb->back($this->translator->get('common.back', $lang), $targetMode === 'ai' ? 'm:ai' : 'm:home');

        $this->adminPanel->render($chatId, $messageId, $this->translator->get('groups.title', $lang), $kb, $lang);
    }

    public function showGroupHub(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $group = $this->groupRepo->find($groupId);
        if ($group === null) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:groups:1');
            $this->adminPanel->render($chatId, $messageId, $this->translator->get('common.group_not_found', $lang), $kb, $lang);
            return;
        }

        $gLang = (string) ($group['language_code'] ?? 'ar');
        $text = $this->translator->get('groups.hub_title', $lang, [
            'group' => InputSanitizer::escapeHtml((string) $group['title']),
            'members' => (int) ($group['member_count'] ?? 0),
            'lang' => Translator::LABELS[$gLang] ?? strtoupper($gLang),
            'bot_admin' => $this->translator->get(((int) ($group['bot_is_admin'] ?? 0) === 1) ? 'common.enabled' : 'common.disabled', $lang),
            'lockdown' => $this->translator->get(((int) ($group['emergency_lockdown'] ?? 0) === 1) ? 'common.enabled' : 'common.disabled', $lang),
            'log_channel' => !empty($group['log_channel_id']) ? "<code>{$group['log_channel_id']}</code>" : $this->translator->get('common.none', $lang),
        ]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('groups.btn_protection', $lang), "g:{$groupId}:prot"),
                Keyboard::btn($this->translator->get('groups.btn_ai', $lang), "g:{$groupId}:ai"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('groups.btn_users', $lang), "g:{$groupId}:usr"),
                Keyboard::btn($this->translator->get('groups.btn_welcome', $lang), "g:{$groupId}:wel"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('groups.btn_rules', $lang), "g:{$groupId}:rul"),
                Keyboard::btn($this->translator->get('groups.btn_lang', $lang), "g:{$groupId}:lang"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('groups.btn_logs', $lang), "g:{$groupId}:log"),
                Keyboard::btn($this->translator->get('groups.btn_stats', $lang), "g:{$groupId}:st"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('groups.btn_auto_replies', $lang), "ar:{$groupId}:list"),
                Keyboard::btn($this->translator->get('si.btn_open', $lang), "si:{$groupId}:hub"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('groups.btn_lockdown', $lang), "g:{$groupId}:lck"),
                Keyboard::btn($this->translator->get('groups.btn_sync', $lang), "g:{$groupId}:syn"),
            ])
            ->back($this->translator->get('common.back', $lang), 'm:groups:1');

        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showGroupLanguage(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $group = $this->groupRepo->find($groupId) ?? [];
        $gLang = (string) ($group['language_code'] ?? 'ar');
        $text = $this->translator->get('lang.group_title', $lang, ['group' => InputSanitizer::escapeHtml((string) ($group['title'] ?? ''))]);
        $kb = Keyboard::make();
        $row = [];
        foreach (Translator::LABELS as $code => $label) {
            $mark = ($code === $gLang) ? '✅ ' : '';
            $row[] = Keyboard::btn("{$mark}{$label}", "gl:{$groupId}:{$code}");
            if (count($row) === 2) {
                $kb->row($row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row($row);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showGroupStats(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $group = $this->groupRepo->find($groupId) ?? [];
        $stats = $this->statsRepo->groupStats($groupId);
        $stats['group'] = InputSanitizer::escapeHtml((string) ($group['title'] ?? $groupId));
        $text = $this->translator->get('stats.group', $lang, $stats);
        $kb = Keyboard::make()
            ->row([Keyboard::btn($this->translator->get('common.refresh', $lang), "g:{$groupId}:st")])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    /** Protection Center Hub (10 independent categories) */
    public function showProtectionHub(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $group = $this->groupRepo->find($groupId) ?? [];
        $p = $this->settingsRepo->getProtection($groupId);
        $c = $this->settingsRepo->getCaptcha($groupId);

        $text = $this->translator->get('prot.hub_title', $lang, ['group' => InputSanitizer::escapeHtml((string) ($group['title'] ?? $groupId))]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($c['is_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_captcha', $lang), "p:{$groupId}:cap"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antispam_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_antispam', $lang), "p:{$groupId}:spam"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiflood_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_antiflood', $lang), "p:{$groupId}:fld"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiraid_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_antiraid', $lang), "p:{$groupId}:raid"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['links_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_links', $lang), "p:{$groupId}:lnk"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['media_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_media', $lang), "p:{$groupId}:med"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['profanity_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_profanity', $lang), "p:{$groupId}:prf"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['account_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('prot.cat_account', $lang), "p:{$groupId}:acc"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('prot.cat_permissions', $lang), "p:{$groupId}:prm"),
                Keyboard::btn($this->translator->get('prot.cat_advanced', $lang), "p:{$groupId}:adv"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");

        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showCaptcha(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $c = $this->settingsRepo->getCaptcha($groupId);
        $enabled = (int) ($c['is_enabled'] ?? 0) === 1;
        $type = (string) ($c['captcha_type'] ?? 'math');

        $text = $this->translator->get('cap.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'type' => $this->translator->get("cap.type_{$type}", $lang),
            'timeout' => (int) ($c['timeout_seconds'] ?? 120),
            'attempts' => (int) ($c['max_attempts'] ?? 3),
            'fail_action' => $this->localizeAction((string) ($c['fail_action'] ?? 'kick'), $lang),
        ]);

        $types = ['math', 'random_number', 'text', 'button', 'multiple_choice', 'custom_question'];
        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('cap.btn_toggle', $lang), "ct:{$groupId}:is_enabled")]);

        $row = [];
        foreach ($types as $t) {
            $mark = ($t === $type) ? '🔘 ' : '';
            $row[] = Keyboard::btn($mark . $this->translator->get("cap.type_{$t}", $lang), "cs:{$groupId}:t:{$t}");
            if (count($row) === 2) {
                $kb->row($row);
                $row = [];
            }
        }
        $sec = $this->translator->get('unit.sec_short', $lang);
        $kb->row([
            Keyboard::btn("60{$sec}", "cs:{$groupId}:o:60"),
            Keyboard::btn("120{$sec}", "cs:{$groupId}:o:120"),
            Keyboard::btn("300{$sec}", "cs:{$groupId}:o:300"),
        ])
        ->row([
            Keyboard::btn($this->translator->get('act.kick', $lang), "cs:{$groupId}:f:kick"),
            Keyboard::btn($this->translator->get('act.mute', $lang), "cs:{$groupId}:f:mute"),
        ])
        ->row([
            Keyboard::btn(MessageFormatter::toggleIcon((int) ($c['restrict_unverified'] ?? 1) === 1) . ' ' . $this->translator->get('cap.btn_restrict', $lang), "ct:{$groupId}:restrict_unverified"),
            Keyboard::btn(MessageFormatter::toggleIcon((int) ($c['exempt_trusted'] ?? 1) === 1) . ' ' . $this->translator->get('cap.btn_exempt_trusted', $lang), "ct:{$groupId}:exempt_trusted"),
        ])
        ->row([
            Keyboard::btn($this->translator->get('cap.btn_custom_q', $lang), "ci:{$groupId}:cq"),
            Keyboard::btn($this->translator->get('cap.btn_custom_msg', $lang), "ci:{$groupId}:cm"),
        ])
        ->row([Keyboard::btn($this->translator->get('cap.btn_custom_btn', $lang), "ci:{$groupId}:cb")])
        ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");

        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showAntiSpam(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $enabled = (int) ($p['antispam_enabled'] ?? 0) === 1;
        $text = $this->translator->get('spam.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'threshold' => (int) ($p['antispam_threshold'] ?? 3),
            'action' => $this->localizeAction((string) ($p['antispam_action'] ?? 'warn'), $lang),
        ]);
        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('prot.cat_antispam', $lang), "pt:{$groupId}:spam:antispam_enabled")])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antispam_duplicate'] ?? 1) === 1) . ' ' . $this->translator->get('spam.duplicate', $lang), "pt:{$groupId}:spam:antispam_duplicate"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antispam_ads'] ?? 1) === 1) . ' ' . $this->translator->get('spam.ads', $lang), "pt:{$groupId}:spam:antispam_ads"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antispam_promo'] ?? 1) === 1) . ' ' . $this->translator->get('spam.promo', $lang), "pt:{$groupId}:spam:antispam_promo"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antispam_links'] ?? 1) === 1) . ' ' . $this->translator->get('spam.links', $lang), "pt:{$groupId}:spam:antispam_links"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antispam_repeated_forward'] ?? 1) === 1) . ' ' . $this->translator->get('spam.forward', $lang), "pt:{$groupId}:spam:antispam_repeated_forward"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antispam_suspicious_account'] ?? 1) === 1) . ' ' . $this->translator->get('spam.suspicious', $lang), "pt:{$groupId}:spam:antispam_suspicious_account"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('act.delete', $lang), "ps:{$groupId}:spam:antispam_action:delete"),
                Keyboard::btn($this->translator->get('act.warn', $lang), "ps:{$groupId}:spam:antispam_action:warn"),
                Keyboard::btn($this->translator->get('act.mute', $lang), "ps:{$groupId}:spam:antispam_action:mute"),
                Keyboard::btn($this->translator->get('act.ban', $lang), "ps:{$groupId}:spam:antispam_action:ban"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showAntiFlood(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $enabled = (int) ($p['antiflood_enabled'] ?? 0) === 1;
        $prog = (int) ($p['antiflood_progressive'] ?? 1) === 1;
        $text = $this->translator->get('flood.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'max' => (int) ($p['antiflood_max_messages'] ?? 5),
            'window' => (int) ($p['antiflood_window_seconds'] ?? 10),
            'action' => $this->localizeAction((string) ($p['antiflood_action'] ?? 'mute'), $lang),
            'prog' => MessageFormatter::toggleIcon($prog),
        ]);
        $sec = $this->translator->get('unit.sec_short', $lang);
        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('prot.cat_antiflood', $lang), "pt:{$groupId}:fld:antiflood_enabled")])
            ->row([
                Keyboard::btn("3/10{$sec}", "ps:{$groupId}:fld:antiflood_max_messages:3"),
                Keyboard::btn("5/10{$sec}", "ps:{$groupId}:fld:antiflood_max_messages:5"),
                Keyboard::btn("8/10{$sec}", "ps:{$groupId}:fld:antiflood_max_messages:8"),
                Keyboard::btn("12/10{$sec}", "ps:{$groupId}:fld:antiflood_max_messages:12"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiflood_repeated_chars'] ?? 1) === 1) . ' ' . $this->translator->get('flood.repeated_chars', $lang), "pt:{$groupId}:fld:antiflood_repeated_chars"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiflood_excessive_emoji'] ?? 1) === 1) . ' ' . $this->translator->get('flood.excessive_emoji', $lang), "pt:{$groupId}:fld:antiflood_excessive_emoji"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiflood_repeated_media'] ?? 1) === 1) . ' ' . $this->translator->get('flood.repeated_media', $lang), "pt:{$groupId}:fld:antiflood_repeated_media"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiflood_burst_detection'] ?? 1) === 1) . ' ' . $this->translator->get('flood.burst', $lang), "pt:{$groupId}:fld:antiflood_burst_detection"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiflood_delete_messages'] ?? 1) === 1) . ' ' . $this->translator->get('flood.delete', $lang), "pt:{$groupId}:fld:antiflood_delete_messages"),
                Keyboard::btn(MessageFormatter::toggleIcon($prog) . ' ' . $this->translator->get('flood.progressive', $lang), "pt:{$groupId}:fld:antiflood_progressive"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('act.delete', $lang), "ps:{$groupId}:fld:antiflood_action:delete"),
                Keyboard::btn($this->translator->get('act.warn', $lang), "ps:{$groupId}:fld:antiflood_action:warn"),
                Keyboard::btn($this->translator->get('act.mute', $lang), "ps:{$groupId}:fld:antiflood_action:mute"),
                Keyboard::btn($this->translator->get('act.kick', $lang), "ps:{$groupId}:fld:antiflood_action:kick"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showAntiRaid(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $enabled = (int) ($p['antiraid_enabled'] ?? 0) === 1;
        $active = (int) ($p['antiraid_active'] ?? 0) === 1;
        $text = $this->translator->get('raid.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'active' => $this->translator->get($active ? 'common.enabled' : 'common.disabled', $lang),
            'threshold' => (int) ($p['antiraid_join_threshold'] ?? 8),
            'window' => (int) ($p['antiraid_window_seconds'] ?? 30),
            'action' => $this->localizeAction((string) ($p['antiraid_action'] ?? 'captcha_escalate'), $lang),
            'recovery' => (int) ($p['antiraid_recovery_minutes'] ?? 15),
        ]);
        $sec = $this->translator->get('unit.sec_short', $lang);
        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('prot.cat_antiraid', $lang), "pt:{$groupId}:raid:antiraid_enabled")])
            ->row([Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['antiraid_suspicious_pattern'] ?? 1) === 1) . ' ' . $this->translator->get('raid.pattern', $lang), "pt:{$groupId}:raid:antiraid_suspicious_pattern")])
            ->row([
                Keyboard::btn($this->translator->get('raid.act_captcha', $lang), "ps:{$groupId}:raid:antiraid_action:captcha_escalate"),
                Keyboard::btn($this->translator->get('raid.act_restrict', $lang), "ps:{$groupId}:raid:antiraid_action:restrict_joins"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('raid.act_lockdown', $lang), "ps:{$groupId}:raid:antiraid_action:lockdown"),
                Keyboard::btn($this->translator->get('raid.act_kick', $lang), "ps:{$groupId}:raid:antiraid_action:kick_new"),
            ])
            ->row([
                Keyboard::btn("5/30{$sec}", "ps:{$groupId}:raid:antiraid_join_threshold:5"),
                Keyboard::btn("8/30{$sec}", "ps:{$groupId}:raid:antiraid_join_threshold:8"),
                Keyboard::btn("15/30{$sec}", "ps:{$groupId}:raid:antiraid_join_threshold:15"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showLinks(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $enabled = (int) ($p['links_enabled'] ?? 0) === 1;
        $text = $this->translator->get('links.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'action' => $this->localizeAction((string) ($p['links_action'] ?? 'delete'), $lang),
        ]);
        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('prot.cat_links', $lang), "pt:{$groupId}:lnk:links_enabled")])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['links_block_external'] ?? 1) === 1) . ' ' . $this->translator->get('links.external', $lang), "pt:{$groupId}:lnk:links_block_external"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['links_block_tg_invite'] ?? 1) === 1) . ' ' . $this->translator->get('links.tg_invite', $lang), "pt:{$groupId}:lnk:links_block_tg_invite"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['links_block_tg_channel'] ?? 1) === 1) . ' ' . $this->translator->get('links.tg_channel', $lang), "pt:{$groupId}:lnk:links_block_tg_channel"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['links_block_tg_group'] ?? 1) === 1) . ' ' . $this->translator->get('links.tg_group', $lang), "pt:{$groupId}:lnk:links_block_tg_group"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['links_block_shorteners'] ?? 1) === 1) . ' ' . $this->translator->get('links.shorteners', $lang), "pt:{$groupId}:lnk:links_block_shorteners"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['links_check_redirects'] ?? 0) === 1) . ' ' . $this->translator->get('links.redirects', $lang), "pt:{$groupId}:lnk:links_check_redirects"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('links.allowlist', $lang), "dm:{$groupId}:allow"),
                Keyboard::btn($this->translator->get('links.blocklist', $lang), "dm:{$groupId}:block"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('act.delete', $lang), "ps:{$groupId}:lnk:links_action:delete"),
                Keyboard::btn($this->translator->get('act.warn', $lang), "ps:{$groupId}:lnk:links_action:warn"),
                Keyboard::btn($this->translator->get('act.mute', $lang), "ps:{$groupId}:lnk:links_action:mute"),
                Keyboard::btn($this->translator->get('act.ban', $lang), "ps:{$groupId}:lnk:links_action:ban"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showDomains(int $groupId, string $type, int $chatId, ?int $messageId, string $lang): void
    {
        $rows = $this->settingsRepo->getDomains($groupId, $type);
        $title = $this->translator->get($type === 'allow' ? 'links.allowlist' : 'links.blocklist', $lang);
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('common.add', $lang), "da:{$groupId}:{$type}")]);
        foreach (array_slice($rows, 0, 12) as $row) {
            $id = (int) $row['id'];
            $dom = (string) $row['domain'];
            $kb->row([Keyboard::btn("🗑 {$dom}", "dd:{$groupId}:{$type}:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "p:{$groupId}:lnk");
        $this->adminPanel->render($chatId, $messageId, "<b>{$title}</b> (" . count($rows) . ")", $kb, $lang);
    }

    public function showMedia(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $enabled = (int) ($p['media_enabled'] ?? 0) === 1;
        $text = $this->translator->get('media.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'action' => $this->localizeAction((string) ($p['media_action'] ?? 'delete'), $lang),
        ]);

        $items = [
            ['photo', 'media_block_photo'], ['video', 'media_block_video'],
            ['gif', 'media_block_gif'], ['sticker', 'media_block_sticker'],
            ['document', 'media_block_document'], ['audio', 'media_block_audio'],
            ['voice', 'media_block_voice'], ['video_note', 'media_block_video_note'],
            ['contact', 'media_block_contact'], ['location', 'media_block_location'],
            ['poll', 'media_block_poll'], ['new_members', 'media_block_new_members'],
        ];

        $kb = Keyboard::make()->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('prot.cat_media', $lang), "pt:{$groupId}:med:media_enabled")]);
        $row = [];
        foreach ($items as [$labelKey, $col]) {
            $row[] = Keyboard::btn(MessageFormatter::toggleIcon((int) ($p[$col] ?? 0) === 1) . ' ' . $this->translator->get("media.{$labelKey}", $lang), "pt:{$groupId}:med:{$col}");
            if (count($row) === 2) {
                $kb->row($row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row($row);
        }
        $kb->row([
            Keyboard::btn($this->translator->get('act.delete', $lang), "ps:{$groupId}:med:media_action:delete"),
            Keyboard::btn($this->translator->get('act.warn', $lang), "ps:{$groupId}:med:media_action:warn"),
            Keyboard::btn($this->translator->get('act.mute', $lang), "ps:{$groupId}:med:media_action:mute"),
        ])->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showProfanity(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $enabled = (int) ($p['profanity_enabled'] ?? 0) === 1;
        $wordsCount = count($this->settingsRepo->listGroupBannedWords($groupId, 1, 200));

        $text = $this->translator->get('prof.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'action' => $this->localizeAction((string) ($p['profanity_action'] ?? 'warn'), $lang),
            'count' => $wordsCount,
        ]);

        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('prot.cat_profanity', $lang), "pt:{$groupId}:prf:profanity_enabled")])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['profanity_lang_ar'] ?? 1) === 1) . ' ' . $this->translator->get('prof.lang_ar', $lang), "pt:{$groupId}:prf:profanity_lang_ar"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['profanity_lang_en'] ?? 1) === 1) . ' ' . $this->translator->get('prof.lang_en', $lang), "pt:{$groupId}:prf:profanity_lang_en"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['profanity_lang_es'] ?? 1) === 1) . ' ' . $this->translator->get('prof.lang_es', $lang), "pt:{$groupId}:prf:profanity_lang_es"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['profanity_lang_ru'] ?? 1) === 1) . ' ' . $this->translator->get('prof.lang_ru', $lang), "pt:{$groupId}:prf:profanity_lang_ru"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['profanity_lang_zh'] ?? 1) === 1) . ' ' . $this->translator->get('prof.lang_zh', $lang), "pt:{$groupId}:prf:profanity_lang_zh"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['profanity_normalize_obfuscation'] ?? 1) === 1) . ' ' . $this->translator->get('prof.obfuscation', $lang), "pt:{$groupId}:prf:profanity_normalize_obfuscation"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('prof.manage_words', $lang), "wl:{$groupId}:1"),
                Keyboard::btn($this->translator->get('prof.manage_exceptions', $lang), "pe:{$groupId}:list"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('act.delete', $lang), "ps:{$groupId}:prf:profanity_action:delete"),
                Keyboard::btn($this->translator->get('act.warn', $lang), "ps:{$groupId}:prf:profanity_action:warn"),
                Keyboard::btn($this->translator->get('act.mute', $lang), "ps:{$groupId}:prf:profanity_action:mute"),
                Keyboard::btn($this->translator->get('act.ban', $lang), "ps:{$groupId}:prf:profanity_action:ban"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showBannedWords(int $groupId, int $chatId, ?int $messageId, string $lang, int $page = 1): void
    {
        $rows = $this->settingsRepo->listGroupBannedWords($groupId, $page, 10);
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('prof.add_word', $lang), "wa:{$groupId}")]);
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $w = mb_substr((string) $row['word'], 0, 28, 'UTF-8');
            $kb->row([Keyboard::btn("🗑 {$w}", "wd:{$groupId}:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "p:{$groupId}:prf");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('prof.manage_words', $lang), $kb, $lang);
    }

    public function showAccount(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $enabled = (int) ($p['account_enabled'] ?? 0) === 1;
        $text = $this->translator->get('acc.title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'action' => $this->localizeAction((string) ($p['account_action'] ?? 'warn'), $lang),
        ]);
        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('prot.cat_account', $lang), "pt:{$groupId}:acc:account_enabled")])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['account_require_username'] ?? 0) === 1) . ' ' . $this->translator->get('acc.require_username', $lang), "pt:{$groupId}:acc:account_require_username"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['account_block_bots'] ?? 1) === 1) . ' ' . $this->translator->get('acc.block_bots', $lang), "pt:{$groupId}:acc:account_block_bots"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['account_block_unauth_invites'] ?? 0) === 1) . ' ' . $this->translator->get('acc.block_unauth_invites', $lang), "pt:{$groupId}:acc:account_block_unauth_invites"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['account_block_rtl_override'] ?? 1) === 1) . ' ' . $this->translator->get('acc.block_rtl', $lang), "pt:{$groupId}:acc:account_block_rtl_override"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['account_block_suspicious_names'] ?? 1) === 1) . ' ' . $this->translator->get('acc.block_suspicious', $lang), "pt:{$groupId}:acc:account_block_suspicious_names"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['account_block_impersonation'] ?? 0) === 1) . ' ' . $this->translator->get('acc.block_impersonation', $lang), "pt:{$groupId}:acc:account_block_impersonation"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showPermissions(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $kb = Keyboard::make()
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['forward_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('perm.fwd_enabled', $lang), "pt:{$groupId}:prm:forward_enabled"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['forward_block_all'] ?? 0) === 1) . ' ' . $this->translator->get('perm.fwd_all', $lang), "pt:{$groupId}:prm:forward_block_all"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['forward_block_channels'] ?? 1) === 1) . ' ' . $this->translator->get('perm.fwd_channels', $lang), "pt:{$groupId}:prm:forward_block_channels"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['forward_block_bots'] ?? 1) === 1) . ' ' . $this->translator->get('perm.fwd_bots', $lang), "pt:{$groupId}:prm:forward_block_bots"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['forward_block_users'] ?? 0) === 1) . ' ' . $this->translator->get('perm.fwd_users', $lang), "pt:{$groupId}:prm:forward_block_users"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['mention_enabled'] ?? 1) === 1) . ' ' . $this->translator->get('perm.mention_enabled', $lang), "pt:{$groupId}:prm:mention_enabled"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['mention_block_mass_tag'] ?? 1) === 1) . ' ' . $this->translator->get('perm.mass_tag', $lang), "pt:{$groupId}:prm:mention_block_mass_tag"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('perm.title', $lang), $kb, $lang);
    }

    public function showAdvanced(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $p = $this->settingsRepo->getProtection($groupId);
        $gs = $this->settingsRepo->getGroupSettings($groupId);
        $kb = Keyboard::make()
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['service_cleanup_enabled'] ?? 1) === 1) . ' ' . $this->translator->get('adv.cleanup_enabled', $lang), "pt:{$groupId}:adv:service_cleanup_enabled"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['service_delete_join'] ?? 1) === 1) . ' ' . $this->translator->get('adv.del_join', $lang), "pt:{$groupId}:adv:service_delete_join"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['service_delete_leave'] ?? 1) === 1) . ' ' . $this->translator->get('adv.del_leave', $lang), "pt:{$groupId}:adv:service_delete_leave"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['service_delete_pin'] ?? 0) === 1) . ' ' . $this->translator->get('adv.del_pin', $lang), "pt:{$groupId}:adv:service_delete_pin"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['service_delete_title_photo'] ?? 0) === 1) . ' ' . $this->translator->get('adv.del_title_photo', $lang), "pt:{$groupId}:adv:service_delete_title_photo"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['poll_protection_enabled'] ?? 0) === 1) . ' ' . $this->translator->get('adv.poll_prot', $lang), "pt:{$groupId}:adv:poll_protection_enabled"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($p['custom_rules_enabled'] ?? 1) === 1) . ' ' . $this->translator->get('adv.custom_rules', $lang), "pt:{$groupId}:adv:custom_rules_enabled"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($gs['delete_group_commands'] ?? 1) === 1) . ' ' . $this->translator->get('adv.del_group_cmds', $lang), "gt:{$groupId}:delete_group_commands"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($gs['delete_admin_ai_command'] ?? 1) === 1) . ' ' . $this->translator->get('adv.del_admin_ai_cmd', $lang), "gt:{$groupId}:delete_admin_ai_command"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($gs['delete_target_on_ai_command'] ?? 1) === 1) . ' ' . $this->translator->get('adv.del_target_ai_cmd', $lang), "gt:{$groupId}:delete_target_on_ai_command"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:prot");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('adv.title', $lang), $kb, $lang);
    }

    public function showWelcome(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $group = $this->groupRepo->find($groupId) ?? [];
        $w = $this->settingsRepo->getWelcome($groupId);
        $gb = $this->settingsRepo->getGoodbye($groupId);
        $wVars = is_string($w['variations_json'] ?? null) ? (json_decode($w['variations_json'], true) ?: []) : [];
        $gbVars = is_string($gb['variations_json'] ?? null) ? (json_decode($gb['variations_json'], true) ?: []) : [];
        $mediaType = (string) ($w['media_type'] ?? 'none');
        $text = $this->translator->get('welcome.title', $lang, [
            'group' => InputSanitizer::escapeHtml((string) ($group['title'] ?? $groupId)),
            'wel_status' => $this->translator->get(((int) ($w['is_enabled'] ?? 1) === 1) ? 'common.enabled' : 'common.disabled', $lang),
            'gb_status' => $this->translator->get(((int) ($gb['is_enabled'] ?? 0) === 1) ? 'common.enabled' : 'common.disabled', $lang),
            'del_prev' => MessageFormatter::toggleIcon((int) ($w['delete_previous'] ?? 1) === 1),
            'cap_int' => MessageFormatter::toggleIcon((int) ($w['integrate_captcha'] ?? 1) === 1),
        ]);
        $text .= "\n" . $this->translator->get('welcome.meta_line', $lang, [
            'w_vars' => is_array($wVars) ? count($wVars) : 0,
            'gb_vars' => is_array($gbVars) ? count($gbVars) : 0,
            'media' => $mediaType,
        ]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('welcome.btn_toggle', $lang), "wt:{$groupId}:wel"),
                Keyboard::btn($this->translator->get('welcome.btn_gb_toggle', $lang), "wt:{$groupId}:gb"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('welcome.btn_edit_msg', $lang), "wi:{$groupId}:wel"),
                Keyboard::btn($this->translator->get('welcome.btn_edit_gb', $lang), "wi:{$groupId}:gb"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('welcome.btn_add_var', $lang), "wi:{$groupId}:wvar"),
                Keyboard::btn($this->translator->get('welcome.btn_add_gb_var', $lang), "wi:{$groupId}:gvar"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('welcome.btn_set_media', $lang), "wi:{$groupId}:wmed"),
                Keyboard::btn($this->translator->get('welcome.btn_clear_media', $lang), "wt:{$groupId}:rmed"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('welcome.btn_preview_wel', $lang), "wt:{$groupId}:pwel"),
                Keyboard::btn($this->translator->get('welcome.btn_preview_gb', $lang), "wt:{$groupId}:pgb"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('welcome.btn_del_prev', $lang), "wt:{$groupId}:del"),
                Keyboard::btn($this->translator->get('welcome.btn_cap_int', $lang), "wt:{$groupId}:cap"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('welcome.btn_add_btn', $lang), "wi:{$groupId}:btn"),
                Keyboard::btn($this->translator->get('welcome.btn_clear_vars', $lang), "wt:{$groupId}:cvar"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showRules(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $rules = $this->settingsRepo->getCustomRules($groupId);
        $text = $this->translator->get('rules.title', $lang, ['count' => count($rules)]);
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('rules.add_btn', $lang), "ra:{$groupId}")]);
        foreach (array_slice($rules, 0, 10) as $rule) {
            $id = (int) $rule['id'];
            $name = mb_substr((string) $rule['rule_name'], 0, 26, 'UTF-8');
            $kb->row([Keyboard::btn("🗑 {$name} ({$rule['action']})", "rd:{$groupId}:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    private function localizeAction(string $action, string $lang): string
    {
        return match ($action) {
            'delete' => $this->translator->get('act.delete', $lang),
            'warn' => $this->translator->get('act.warn', $lang),
            'mute' => $this->translator->get('act.mute', $lang),
            'kick' => $this->translator->get('act.kick', $lang),
            'ban' => $this->translator->get('act.ban', $lang),
            'captcha_escalate' => $this->translator->get('raid.act_captcha', $lang),
            'restrict_joins' => $this->translator->get('raid.act_restrict', $lang),
            'lockdown' => $this->translator->get('raid.act_lockdown', $lang),
            'kick_new' => $this->translator->get('raid.act_kick', $lang),
            default => $action,
        };
    }
}
