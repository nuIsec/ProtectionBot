<?php

declare(strict_types=1);

namespace App\Admin;

use App\Database\Repositories\AutoReplyRepository;
use App\Database\Repositories\BroadcastRepository;
use App\Database\Repositories\DevChannelRepository;
use App\Database\Repositories\MandatorySubRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\SocialAiRepository;
use App\Database\Repositories\StatsRepository;
use App\Database\Repositories\UserRepository;
use App\Languages\Translator;
use App\Logging\Logger;
use App\Security\Authorization;
use App\Security\InputSanitizer;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Modular Telegram Admin Panel views for V3 features:
 *  - Mandatory Subscription Manager (channels, groups, website links, real bot-admin check)
 *  - Broadcast Center (all users, selected users, groups, all, media/forward, schedule, cancel, progress)
 *  - Development / Updates Channel Manager (DB-backed, per-language labels, preview)
 *  - Global Admins, Bot User Ban/Unban & Lookup, Activity Logs, Secret-Scrubbed Error Logs
 *  - Global & Group Multilingual Auto-Replies Manager (triggers, responses, mode, import/export JSON)
 */
final class V3AdminPanel
{
    public function __construct(
        private readonly AdminPanel $adminPanel,
        private readonly BotClient $bot,
        private readonly MandatorySubRepository $msubRepo,
        private readonly BroadcastRepository $bcRepo,
        private readonly AutoReplyRepository $arRepo,
        private readonly DevChannelRepository $dcRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly UserRepository $userRepo,
        private readonly StatsRepository $statsRepo,
        private readonly Authorization $auth,
        private readonly Translator $translator,
        private readonly Logger $logger,
        private readonly ?SocialAiRepository $socialRepo = null
    ) {}

    // =========================================================================
    // Mandatory Subscription (Super Admin)
    // =========================================================================

    public function showMandatorySubHub(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $enabled = $this->settingsRepo->getBotSetting('mandatory_sub_enabled', '0') === '1';
        $sources = $this->msubRepo->listAll();
        $text = $this->translator->get('ms.hub_title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'count' => count($sources),
        ]);

        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('ms.btn_toggle_global', $lang), 'ms:tgl')])
            ->row([
                Keyboard::btn($this->translator->get('ms.btn_add_channel', $lang), 'ms:add:ch'),
                Keyboard::btn($this->translator->get('ms.btn_add_group', $lang), 'ms:add:gr'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ms.btn_add_website', $lang), 'ms:add:wb'),
                Keyboard::btn($this->translator->get('ms.btn_edit_msg', $lang), 'ms:msg'),
            ]);

        foreach (array_slice($sources, 0, 12) as $src) {
            $id = (int) $src['id'];
            $icon = MessageFormatter::toggleIcon((int) ($src['is_active'] ?? 0) === 1);
            $typeIcon = match ((string) ($src['source_type'] ?? 'channel')) {
                'group' => '👥',
                'website' => '🌐',
                default => '📢',
            };
            $title = mb_substr((string) ($src['title'] ?? $id), 0, 26, 'UTF-8');
            $kb->row([Keyboard::btn("{$icon} {$typeIcon} {$title}", "ms:d:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'm:bot');
        $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
    }

    public function showMandatorySubDetail(int $userId, int $id, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $src = $this->msubRepo->find($id);
        if ($src === null) {
            $this->showMandatorySubHub($userId, $chatId, $msgId, $lang);
            return;
        }
        $active = (int) ($src['is_active'] ?? 0) === 1;
        $botAdm = (int) ($src['bot_is_admin'] ?? 0) === 1;
        $text = $this->translator->get('ms.detail_title', $lang, [
            'title' => InputSanitizer::escapeHtml((string) ($src['title'] ?? '')),
            'type' => (string) ($src['source_type'] ?? 'channel'),
            'status' => $this->translator->get($active ? 'common.enabled' : 'common.disabled', $lang),
            'bot_admin' => $this->translator->get($botAdm ? 'common.on' : 'common.off', $lang),
            'url' => InputSanitizer::escapeHtml((string) ($src['url'] ?? '')),
        ]);
        if (!empty($src['chat_id'])) {
            $text .= "\n🆔 <code>" . (int) $src['chat_id'] . '</code>';
        }
        if (!empty($src['username'])) {
            $text .= '  •  @' . InputSanitizer::escapeHtml((string) $src['username']);
        }
        $kb = Keyboard::make()
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon($active) . ' ' . $this->translator->get('ms.btn_toggle_src', $lang), "ms:t:{$id}"),
                Keyboard::btn($this->translator->get('ms.btn_check_admin', $lang), "ms:chk:{$id}"),
            ])
            ->row([Keyboard::btn($this->translator->get('common.delete', $lang), "ms:r:{$id}")])
            ->back($this->translator->get('common.back', $lang), 'ms:hub');
        $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
    }

    // =========================================================================
    // Broadcast Center (Super Admin)
    // =========================================================================

    public function showBroadcastHub(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $jobs = $this->bcRepo->listRecent(8);
        $text = $this->translator->get('bc.hub_title', $lang, ['count' => $this->bcRepo->countAll()]);
        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('bc.scope_all_users', $lang), 'bc:new:all_users'),
                Keyboard::btn($this->translator->get('bc.scope_groups', $lang), 'bc:new:groups'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('bc.scope_selected', $lang), 'bc:new:selected_users'),
                Keyboard::btn($this->translator->get('bc.scope_all', $lang), 'bc:new:all'),
            ]);
        foreach ($jobs as $j) {
            $id = (int) $j['id'];
            $st = (string) ($j['status'] ?? 'pending');
            $sent = (int) ($j['sent_count'] ?? 0);
            $tot = (int) ($j['total_targets'] ?? 0);
            $kb->row([Keyboard::btn("#{$id} [{$st}] {$sent}/{$tot}", "bc:j:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'm:bot');
        $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
    }

    public function showBroadcastDetail(int $userId, int $jobId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $job = $this->bcRepo->find($jobId);
        if ($job === null) {
            $this->showBroadcastHub($userId, $chatId, $msgId, $lang);
            return;
        }
        $status = (string) ($job['status'] ?? 'pending');
        $text = $this->translator->get('bc.detail', $lang, [
            'id' => $jobId,
            'status' => $status,
            'scope' => (string) ($job['target_scope'] ?? ''),
            'type' => (string) ($job['content_type'] ?? ''),
            'sent' => (int) ($job['sent_count'] ?? 0),
            'failed' => (int) ($job['failed_count'] ?? 0),
            'total' => (int) ($job['total_targets'] ?? 0),
            'sched' => !empty($job['scheduled_at']) ? (string) $job['scheduled_at'] : $this->translator->get('common.none', $lang),
        ]);
        $kb = Keyboard::make();
        if (in_array($status, ['pending', 'scheduled', 'running'], true)) {
            $kb->row([
                Keyboard::btn($this->translator->get('bc.btn_run_now', $lang), "bc:run:{$jobId}"),
                Keyboard::btn($this->translator->get('bc.btn_cancel', $lang), "bc:c:{$jobId}"),
            ]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'bc:hub');
        $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
    }

    // =========================================================================
    // Development / Updates Channel (Super Admin)
    // =========================================================================

    public function showDevChannelHub(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $dc = $this->dcRepo->get();
        $enabled = (int) ($dc['is_enabled'] ?? 0) === 1;
        $onStart = (int) ($dc['show_on_start'] ?? 1) === 1;
        $onHelp = (int) ($dc['show_on_help'] ?? 1) === 1;
        $url = !empty($dc['channel_url']) ? InputSanitizer::escapeHtml((string) $dc['channel_url']) : $this->translator->get('common.none', $lang);

        $text = $this->translator->get('dc.hub_title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'url' => $url,
            'on_start' => $this->translator->get($onStart ? 'common.on' : 'common.off', $lang),
            'on_help' => $this->translator->get($onHelp ? 'common.on' : 'common.off', $lang),
        ]);

        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('dc.btn_toggle', $lang), 'dc:tgl')])
            ->row([
                Keyboard::btn($this->translator->get('dc.btn_set', $lang), 'dc:set'),
                Keyboard::btn($this->translator->get('dc.btn_remove', $lang), 'dc:rm'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('dc.btn_edit_label', $lang), 'dc:lbl'),
                Keyboard::btn($this->translator->get('dc.btn_preview', $lang), 'dc:prev'),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon($onStart) . ' ' . $this->translator->get('dc.btn_on_start', $lang), 'dc:st'),
                Keyboard::btn(MessageFormatter::toggleIcon($onHelp) . ' ' . $this->translator->get('dc.btn_on_help', $lang), 'dc:hlp'),
            ])
            ->back($this->translator->get('common.back', $lang), 'm:bot');
        $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
    }

    public function showDevChannelLabelPicker(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $kb = Keyboard::make();
        $row = [];
        foreach (Translator::LABELS as $code => $label) {
            $row[] = Keyboard::btn($label, "dc:el:{$code}");
            if (count($row) === 2) {
                $kb->row($row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row($row);
        }
        $kb->back($this->translator->get('common.back', $lang), 'dc:hub');
        $this->adminPanel->render($chatId, $msgId, $this->translator->get('dc.pick_lang', $lang), $kb, $lang);
    }

    // =========================================================================
    // Global Admins, Banned Users, Lookup, Activity & Error Logs (Super Admin)
    // =========================================================================

    public function showGlobalAdmins(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $admins = $this->userRepo->listGlobalAdmins();
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('ad.btn_add_admin', $lang), 'ad:add')]);
        foreach ($admins as $adm) {
            $aid = (int) $adm['telegram_id'];
            $name = mb_substr(trim((string) ($adm['first_name'] ?? $aid)), 0, 24, 'UTF-8');
            $kb->row([Keyboard::btn("🗑 {$name} ({$aid})", "ad:rm:{$aid}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'm:bot');
        $this->adminPanel->render($chatId, $msgId, $this->translator->get('ad.admins_title', $lang, ['count' => count($admins)]), $kb, $lang);
    }

    public function showBannedUsers(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $banned = $this->userRepo->listBannedUsers(15);
        $kb = Keyboard::make()->row([
            Keyboard::btn($this->translator->get('ad.btn_ban_user', $lang), 'ad:ban'),
            Keyboard::btn($this->translator->get('ad.btn_lookup_user', $lang), 'ad:look'),
        ]);
        foreach ($banned as $u) {
            $uid = (int) $u['telegram_id'];
            $name = mb_substr(trim((string) ($u['first_name'] ?? $uid)), 0, 22, 'UTF-8');
            $kb->row([Keyboard::btn("🔓 {$name} ({$uid})", "ad:unb:{$uid}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'm:bot');
        $this->adminPanel->render($chatId, $msgId, $this->translator->get('ad.bans_title', $lang, ['count' => count($banned)]), $kb, $lang);
    }

    public function showActivityLogs(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $logs = $this->statsRepo->listRecentAuditLogs(12);
        $lines = [$this->translator->get('ad.logs_title', $lang)];
        if ($logs === []) {
            $lines[] = $this->translator->get('common.none', $lang);
        } else {
            foreach ($logs as $row) {
                $evt = InputSanitizer::escapeHtml((string) ($row['event_type'] ?? ''));
                $ts = substr((string) ($row['created_at'] ?? ''), 0, 16);
                $actor = $row['actor_user_id'] ?? '-';
                $lines[] = "• <code>{$ts}</code> — <b>{$evt}</b> (#{$actor})";
            }
        }
        $kb = Keyboard::make()
            ->row([Keyboard::btn($this->translator->get('common.refresh', $lang), 'ad:logs')])
            ->back($this->translator->get('common.back', $lang), 'm:bot');
        $this->adminPanel->render($chatId, $msgId, implode("\n", $lines), $kb, $lang);
    }

    public function showErrorLogs(int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        if (!$this->denyIfNotSuper($userId, $chatId, $msgId, $lang)) {
            return;
        }
        $errs = $this->logger->readRecentErrors(10);
        $lines = [$this->translator->get('ad.errors_title', $lang)];
        if ($errs === []) {
            $lines[] = $this->translator->get('ad.no_errors', $lang);
        } else {
            foreach ($errs as $e) {
                $msg = InputSanitizer::escapeHtml($e['msg']);
                $lines[] = "• <code>{$e['ts']}</code> [<b>{$e['level']}</b>] {$msg}";
            }
        }
        $kb = Keyboard::make()
            ->row([Keyboard::btn($this->translator->get('common.refresh', $lang), 'ad:errs')])
            ->back($this->translator->get('common.back', $lang), 'm:bot');
        $this->adminPanel->render($chatId, $msgId, implode("\n", $lines), $kb, $lang);
    }

    // =========================================================================
    // Auto-Replies Manager (Global when $groupId === 0, else Group-specific)
    // =========================================================================

    public function showAutoRepliesList(int $groupId, int $chatId, ?int $msgId, string $lang): void
    {
        $scopeChatId = $groupId === 0 ? null : $groupId;
        $triggers = $this->arRepo->listTriggers($scopeChatId, 20);
        $globalEnabled = $this->settingsRepo->getBotSetting('global_auto_replies_enabled', '1') === '1';

        $text = $this->translator->get('ar.title', $lang, [
            'count' => count($triggers),
            'status' => $this->translator->get($globalEnabled ? 'common.enabled' : 'common.disabled', $lang),
        ]);

        $kb = Keyboard::make();
        if ($groupId === 0) {
            $kb->row([Keyboard::btn(MessageFormatter::toggleIcon($globalEnabled) . ' ' . $this->translator->get('ar.btn_toggle_global', $lang), 'ad:gar')]);
        }
        $kb->row([
            Keyboard::btn($this->translator->get('ar.btn_add', $lang), "ar:{$groupId}:add"),
            Keyboard::btn($this->translator->get('ar.btn_export', $lang), "ar:{$groupId}:exp"),
            Keyboard::btn($this->translator->get('ar.btn_import', $lang), "ar:{$groupId}:imp"),
        ]);
        foreach (array_slice($triggers, 0, 12) as $tr) {
            $id = (int) $tr['id'];
            $icon = MessageFormatter::toggleIcon((int) ($tr['is_enabled'] ?? 1) === 1);
            $label = mb_substr((string) ($tr['trigger_text'] ?? ''), 0, 24, 'UTF-8');
            $rc = (int) ($tr['resp_count'] ?? 0);
            $kb->row([Keyboard::btn("{$icon} {$label} ({$rc})", "ar:{$groupId}:d:{$id}")]);
        }
        $back = $groupId === 0 ? 'm:bot' : "g:{$groupId}:hub";
        $kb->back($this->translator->get('common.back', $lang), $back);
        $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
    }

    public function showAutoReplyDetail(int $groupId, int $replyId, int $chatId, ?int $msgId, string $lang): void
    {
        $tr = $this->arRepo->find($replyId);
        if ($tr === null) {
            $this->showAutoRepliesList($groupId, $chatId, $msgId, $lang);
            return;
        }
        $resps = $this->arRepo->getResponses($replyId);
        $enabled = (int) ($tr['is_enabled'] ?? 1) === 1;
        $mode = (string) ($tr['reply_mode'] ?? 'reply');

        $lines = [
            $this->translator->get('ar.detail_title', $lang, [
                'trigger' => InputSanitizer::escapeHtml((string) ($tr['trigger_text'] ?? '')),
                'match' => (string) ($tr['match_type'] ?? 'contains'),
                'lang' => $tr['language_code'] ? strtoupper((string) $tr['language_code']) : $this->translator->get('common.none', $lang),
                'mode' => $mode,
                'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
                'count' => count($resps),
            ]),
        ];
        foreach (array_slice($resps, 0, 5) as $r) {
            $lines[] = '• ' . InputSanitizer::escapeHtml(mb_substr((string) ($r['response_text'] ?? ''), 0, 80, 'UTF-8'));
        }

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('ar.btn_toggle', $lang), "ar:{$groupId}:t:{$replyId}"),
                Keyboard::btn($this->translator->get('ar.btn_mode', $lang), "ar:{$groupId}:m:{$replyId}"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ar.btn_add_resp', $lang), "ar:{$groupId}:resp:{$replyId}"),
                Keyboard::btn($this->translator->get('common.delete', $lang), "ar:{$groupId}:del:{$replyId}"),
            ])
            ->back($this->translator->get('common.back', $lang), "ar:{$groupId}:list");
        $this->adminPanel->render($chatId, $msgId, implode("\n", $lines), $kb, $lang);
    }

    public function showProfanityExceptions(int $groupId, int $chatId, ?int $msgId, string $lang): void
    {
        $rows = $this->settingsRepo->listProfanityExceptions($groupId, 1, 15);
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('prof.add_exception', $lang), "pe:{$groupId}:add")]);
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $w = mb_substr((string) $row['word'], 0, 28, 'UTF-8');
            $kb->row([Keyboard::btn("🗑 {$w}", "pe:{$groupId}:del:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "p:{$groupId}:prf");
        $this->adminPanel->render($chatId, $msgId, $this->translator->get('prof.exceptions_title', $lang, ['count' => count($rows)]), $kb, $lang);
    }

    // =========================================================================
    // Social AI Interaction Settings (Per-Group Admin)
    // =========================================================================

    public function showSocialAiHub(int $groupId, int $chatId, ?int $msgId, string $lang): void
    {
        if ($this->socialRepo === null) {
            return;
        }
        $s = $this->socialRepo->getSettings($groupId);
        $enabled = (int) ($s['is_enabled'] ?? 0) === 1;
        $quiet = (int) ($s['quiet_mode'] ?? 0) === 1;
        $allowedLangs = $this->socialRepo->getAllowedLangs($s);
        $exempt = $this->socialRepo->getExemptUsers($s);

        $text = $this->translator->get('si.hub_title', $lang, [
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'freq' => (int) ($s['frequency_pct'] ?? 60),
            'cd_user' => (int) ($s['cooldown_user_sec'] ?? 30),
            'cd_group' => (int) ($s['cooldown_group_sec'] ?? 10),
            'max_hr' => (int) ($s['max_per_hour'] ?? 20),
            'quiet' => MessageFormatter::toggleIcon($quiet),
            'langs' => strtoupper(implode(', ', $allowedLangs)),
            'exempt' => count($exempt),
            'personality' => InputSanitizer::escapeHtml(mb_substr((string) ($s['personality'] ?? '-'), 0, 80, 'UTF-8')),
        ]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('si.btn_toggle', $lang), "si:{$groupId}:t:is_enabled"),
                Keyboard::btn(MessageFormatter::toggleIcon($quiet) . ' ' . $this->translator->get('si.btn_quiet', $lang), "si:{$groupId}:t:quiet_mode"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($s['auto_greetings'] ?? 1) === 1) . ' ' . $this->translator->get('si.btn_auto_greet', $lang), "si:{$groupId}:t:auto_greetings"),
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($s['reply_greetings'] ?? 1) === 1) . ' ' . $this->translator->get('si.btn_reply_greet', $lang), "si:{$groupId}:t:reply_greetings"),
            ])
            ->row([
                Keyboard::btn(MessageFormatter::toggleIcon((int) ($s['reply_questions'] ?? 0) === 1) . ' ' . $this->translator->get('si.btn_reply_q', $lang), "si:{$groupId}:t:reply_questions"),
            ])
            ->row([
                Keyboard::btn('25%', "si:{$groupId}:f:25"),
                Keyboard::btn('50%', "si:{$groupId}:f:50"),
                Keyboard::btn('75%', "si:{$groupId}:f:75"),
                Keyboard::btn('100%', "si:{$groupId}:f:100"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('si.btn_langs', $lang), "si:{$groupId}:langs"),
                Keyboard::btn($this->translator->get('si.btn_personality', $lang), "si:{$groupId}:pers"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('si.btn_limits', $lang), "si:{$groupId}:lim"),
                Keyboard::btn($this->translator->get('si.btn_exempt', $lang), "si:{$groupId}:ex"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");

        $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
    }

    public function showSocialAiLangs(int $groupId, int $chatId, ?int $msgId, string $lang): void
    {
        if ($this->socialRepo === null) {
            return;
        }
        $s = $this->socialRepo->getSettings($groupId);
        $allowed = $this->socialRepo->getAllowedLangs($s);
        $kb = Keyboard::make();
        $row = [];
        foreach (Translator::LABELS as $code => $label) {
            $mark = in_array($code, $allowed, true) ? '✅ ' : '⛔ ';
            $row[] = Keyboard::btn("{$mark}{$label}", "si:{$groupId}:sl:{$code}");
            if (count($row) === 2) {
                $kb->row($row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row($row);
        }
        $kb->back($this->translator->get('common.back', $lang), "si:{$groupId}:hub");
        $this->adminPanel->render($chatId, $msgId, $this->translator->get('si.langs_title', $lang), $kb, $lang);
    }

    private function denyIfNotSuper(int $userId, int $chatId, ?int $msgId, string $lang): bool
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->adminPanel->render($chatId, $msgId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return false;
        }
        return true;
    }
}
