<?php

declare(strict_types=1);

namespace App\Admin;

use App\Database\Repositories\DevChannelRepository;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\StartScreenRepository;
use App\Database\Repositories\StatsRepository;
use App\Database\Repositories\UserRepository;
use App\Security\InputSanitizer;
use App\Languages\Translator;
use App\Security\Authorization;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Private Telegram Main Menu, Language Settings, Bot Settings, Statistics, and Help.
 * Edits existing messages whenever possible to keep chat clean and compact.
 */
final class AdminPanel
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly GroupRepository $groupRepo,
        private readonly UserRepository $userRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly StartScreenRepository $startScreenRepo,
        private readonly StatsRepository $statsRepo,
        private readonly Authorization $auth,
        private readonly Translator $translator,
        private readonly string $botName,
        private readonly ?DevChannelRepository $devChannelRepo = null
    ) {}

    public function render(int $chatId, ?int $messageId, string $text, Keyboard $keyboard, string $lang): void
    {
        $formatted = MessageFormatter::applyDirection($text, $lang);
        $opts = ['reply_markup' => $keyboard->toArray()];

        if ($messageId !== null && $messageId > 0) {
            $res = $this->bot->editMessageText($chatId, $messageId, $formatted, $opts);
            if (($res['ok'] ?? false) === true) {
                return;
            }
            $desc = strtolower((string) ($res['description'] ?? ''));
            if (str_contains($desc, 'message is not modified')) {
                return;
            }
        }
        $this->bot->sendMessage($chatId, $formatted, $opts);
    }

    /**
     * Renders the private /start welcome screen ONLY:
     *   Welcome Image (if enabled & configured) -> Title & Description -> Inline Buttons.
     * Falls back seamlessly to sendMessage if image is disabled/absent or sendPhoto fails.
     * NEVER call this inside groups, /admin, /menu, /help, or other panels.
     */
    public function showStartScreen(int $userId, int $chatId, string $lang): void
    {
        $isSuper = $this->auth->isSuperAdmin($userId);
        $groupsCount = $this->groupRepo->countAccessibleGroups($userId, $isSuper);
        $hasGroups = $groupsCount > 0;
        $locale = $this->startScreenRepo->getLocale($lang);

        $customTitle = is_string($locale['title'] ?? null) && trim($locale['title']) !== '' ? $locale['title'] : null;
        $customDesc = is_string($locale['description'] ?? null) && trim($locale['description']) !== '' ? $locale['description'] : null;

        $title = $customTitle !== null
            ? '<b>' . InputSanitizer::escapeHtml($customTitle) . '</b>'
            : $this->translator->get('ss.default_title', $lang, ['bot' => InputSanitizer::escapeHtml($this->botName)]);

        $desc = $customDesc !== null
            ? InputSanitizer::escapeHtml($customDesc)
            : $this->translator->get(($isSuper || $hasGroups) ? 'ss.default_desc' : 'ss.user_desc', $lang, ['groups' => $groupsCount]);

        $text = MessageFormatter::applyDirection("{$title}\n\n{$desc}", $lang);

        $kb = Keyboard::make();
        $buttons = $this->startScreenRepo->listButtons(true);
        if ($buttons === []) {
            $kb = $this->buildDefaultMenuKeyboard($lang, $isSuper, $hasGroups);
        } else {
            $visibleBtns = [];
            foreach ($buttons as $btn) {
                $slot = (string) ($btn['slot_key'] ?? '');
                $type = (string) ($btn['button_type'] ?? 'callback');
                $target = (string) ($btn['action_value'] ?? 'noop');

                // STRICT ROLE VISIBILITY: hide admin/global controls from unauthorized roles
                if ($type !== 'url' && !$this->isButtonAllowedForRole($slot, $target, $isSuper, $hasGroups)) {
                    continue;
                }

                $label = $this->resolveStartButtonLabel($btn, $lang);
                $visibleBtns[] = $type === 'url'
                    ? ['btn' => Keyboard::url($label, $target), 'len' => mb_strlen($label, 'UTF-8')]
                    : ['btn' => Keyboard::btn($label, $target), 'len' => mb_strlen($label, 'UTF-8')];
            }

            // Pack visible buttons neatly for narrow mobile screens (2-col for short labels, 1-col for long labels)
            $buffer = [];
            foreach ($visibleBtns as $item) {
                if ($item['len'] > 22) {
                    if ($buffer !== []) {
                        $kb->row($buffer);
                        $buffer = [];
                    }
                    $kb->row([$item['btn']]);
                    continue;
                }
                $buffer[] = $item['btn'];
                if (count($buffer) === 2) {
                    $kb->row($buffer);
                    $buffer = [];
                }
            }
            if ($buffer !== []) {
                $kb->row($buffer);
            }
        }

        if ($this->devChannelRepo !== null) {
            $dcBtn = $this->devChannelRepo->getButtonFor('start', $lang, $this->translator);
            if ($dcBtn !== null) {
                $kb->row([Keyboard::url($dcBtn['label'], $dcBtn['url'])]);
            }
        }

        $opts = ['reply_markup' => $kb->toArray()];
        $imageFileId = $this->startScreenRepo->getEffectiveImageFileId($lang);

        if ($imageFileId !== null && $imageFileId !== '') {
            $caption = $text;
            if (mb_strlen($caption, 'UTF-8') > 1024) {
                $plain = MessageFormatter::applyDirection(trim(strip_tags("{$title}\n\n{$desc}")), $lang);
                $caption = mb_substr($plain, 0, 1020, 'UTF-8') . '…';
            }
            $res = $this->bot->sendPhoto($chatId, $imageFileId, $caption, $opts);
            if (($res['ok'] ?? false) === true) {
                return;
            }
        }

        $this->bot->sendMessage($chatId, $text, $opts);
    }

    public function showMainMenu(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $isSuper = $this->auth->isSuperAdmin($userId);
        $groupsCount = $this->groupRepo->countAccessibleGroups($userId, $isSuper);
        $hasGroups = $groupsCount > 0;

        $textKey = ($isSuper || $hasGroups) ? 'menu.title' : 'ss.user_desc';
        $text = $this->translator->get($textKey, $lang, [
            'bot' => $this->botName,
            'groups' => $groupsCount,
        ]);

        $kb = $this->buildDefaultMenuKeyboard($lang, $isSuper, $hasGroups);

        $this->render($chatId, $messageId, $text, $kb, $lang);
    }

    private function isButtonAllowedForRole(string $slot, string $target, bool $isSuper, bool $hasGroups): bool
    {
        // Global Bot Settings & Global Stats: SUPER ADMIN ONLY
        if (in_array($slot, ['bot_settings', 'stats'], true) || in_array($target, ['m:bot', 'm:stats'], true)) {
            return $isSuper;
        }
        // Group Management / Protection / Users: SUPER ADMIN or delegated group admin
        if (in_array($slot, ['groups', 'protection', 'users'], true)
            || str_starts_with($target, 'm:groups')
            || str_starts_with($target, 'm:prot')
            || str_starts_with($target, 'm:users')
        ) {
            return $isSuper || $hasGroups;
        }
        return true;
    }

    private function buildDefaultMenuKeyboard(string $lang, bool $isSuper = false, bool $hasGroups = false): Keyboard
    {
        $kb = Keyboard::make();

        if ($isSuper) {
            return $kb
                ->row([
                    Keyboard::btn($this->translator->get('menu.groups', $lang), 'm:groups:1'),
                    Keyboard::btn($this->translator->get('menu.protection', $lang), 'm:prot:1'),
                ])
                ->row([
                    Keyboard::btn($this->translator->get('menu.ai', $lang), 'm:ai'),
                    Keyboard::btn($this->translator->get('menu.users', $lang), 'm:users:1'),
                ])
                ->row([
                    Keyboard::btn($this->translator->get('menu.stats', $lang), 'm:stats'),
                    Keyboard::btn($this->translator->get('menu.lang', $lang), 'm:lang'),
                ])
                ->row([
                    Keyboard::btn($this->translator->get('menu.bot_settings', $lang), 'm:bot'),
                    Keyboard::btn($this->translator->get('menu.help', $lang), 'm:help'),
                ]);
        }

        if ($hasGroups) {
            return $kb
                ->row([
                    Keyboard::btn($this->translator->get('menu.groups', $lang), 'm:groups:1'),
                    Keyboard::btn($this->translator->get('menu.protection', $lang), 'm:prot:1'),
                ])
                ->row([
                    Keyboard::btn($this->translator->get('menu.ai', $lang), 'm:ai'),
                    Keyboard::btn($this->translator->get('menu.users', $lang), 'm:users:1'),
                ])
                ->row([
                    Keyboard::btn($this->translator->get('menu.lang', $lang), 'm:lang'),
                    Keyboard::btn($this->translator->get('menu.help', $lang), 'm:help'),
                ]);
        }

        // Ordinary user: ZERO admin controls exposed
        return $kb
            ->row([
                Keyboard::btn($this->translator->get('menu.lang', $lang), 'm:lang'),
                Keyboard::btn($this->translator->get('menu.help', $lang), 'm:help'),
            ]);
    }

    /** @param array<string, mixed> $btn */
    private function resolveStartButtonLabel(array $btn, string $lang): string
    {
        $labels = $this->startScreenRepo->decodeLabels(is_string($btn['labels_json'] ?? null) ? $btn['labels_json'] : null);
        if (isset($labels[$lang]) && trim($labels[$lang]) !== '') {
            return $labels[$lang];
        }
        $slot = (string) ($btn['slot_key'] ?? '');
        if (isset(StartScreenRepository::BUILTIN_LABEL_KEYS[$slot])) {
            return $this->translator->get(StartScreenRepository::BUILTIN_LABEL_KEYS[$slot], $lang);
        }
        if (isset($labels['ar']) && trim($labels['ar']) !== '') {
            return $labels['ar'];
        }
        foreach ($labels as $fallback) {
            if (trim($fallback) !== '') {
                return $fallback;
            }
        }
        return $slot !== '' ? $slot : $this->translator->get('common.none', $lang);
    }

    public function showLanguages(int $chatId, ?int $messageId, string $lang): void
    {
        $text = $this->translator->get('lang.title', $lang);
        $kb = Keyboard::make();
        $row = [];
        foreach (Translator::LABELS as $code => $label) {
            $mark = ($code === $lang) ? '✅ ' : '';
            $row[] = Keyboard::btn("{$mark}{$label}", "sl:{$code}");
            if (count($row) === 2) {
                $kb->row($row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row($row);
        }
        $kb->back($this->translator->get('common.back', $lang), 'm:home');

        $this->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showBotSettings(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }

        $maintenance = $this->settingsRepo->getBotSetting('maintenance_mode', '0') === '1';
        $globalAi = $this->settingsRepo->getBotSetting('global_ai_enabled', '1') === '1';
        $defaultLang = (string) $this->settingsRepo->getBotSetting('default_language', 'ar');
        $stats = $this->statsRepo->globalStats();

        $text = $this->translator->get('bot.title', $lang, [
            'default_lang' => strtoupper($defaultLang),
            'maintenance' => $this->translator->get($maintenance ? 'common.enabled' : 'common.disabled', $lang),
            'ai_global' => $this->translator->get($globalAi ? 'common.enabled' : 'common.disabled', $lang),
            'groups' => $stats['groups'],
            'users' => $stats['users'],
        ]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('bot.welcome_screen', $lang), 'ss:hub'),
                Keyboard::btn($this->translator->get('bot.dev_channel', $lang), 'dc:hub'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('bot.mandatory_sub', $lang), 'ms:hub'),
                Keyboard::btn($this->translator->get('bot.broadcasts', $lang), 'bc:hub'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('bot.global_admins', $lang), 'ad:admins'),
                Keyboard::btn($this->translator->get('bot.banned_users', $lang), 'ad:bans'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('bot.global_auto_replies', $lang), 'ar:0:list'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('bot.activity_logs', $lang), 'ad:logs'),
                Keyboard::btn($this->translator->get('bot.error_logs', $lang), 'ad:errs'),
            ])
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($maintenance) . ' ' . $this->translator->get('bot.toggle_maintenance', $lang), 'bs:maint')])
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($globalAi) . ' ' . $this->translator->get('bot.toggle_ai', $lang), 'bs:ai')])
            ->row([Keyboard::btn($this->translator->get('common.refresh', $lang), 'm:bot')])
            ->back($this->translator->get('common.back', $lang), 'm:home');

        $this->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showStartScreenHub(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }

        $s = $this->startScreenRepo->getSettings();
        $enabled = ((int) ($s['image_enabled'] ?? 1)) === 1;
        $hasImg = is_string($s['current_image_file_id'] ?? null) && $s['current_image_file_id'] !== '';
        $hasDef = is_string($s['default_image_file_id'] ?? null) && $s['default_image_file_id'] !== '';

        $text = $this->translator->get('ss.hub_title', $lang, [
            'img_status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'has_img' => $this->translator->get($hasImg ? 'common.on' : 'common.off', $lang),
            'has_def' => $this->translator->get($hasDef ? 'common.on' : 'common.off', $lang),
        ]);

        $kb = Keyboard::make()
            ->row([Keyboard::btn($this->translator->get('ss.btn_image_menu', $lang), 'ss:img')])
            ->row([
                Keyboard::btn($this->translator->get('ss.btn_edit_title', $lang), 'ss:tl'),
                Keyboard::btn($this->translator->get('ss.btn_edit_desc', $lang), 'ss:dl'),
            ])
            ->row([Keyboard::btn($this->translator->get('ss.btn_buttons', $lang), 'ss:btns')])
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('ss.btn_toggle_img', $lang), 'ss:itgl')])
            ->row([Keyboard::btn($this->translator->get('ss.btn_restore_screen', $lang), 'ss:rst')])
            ->back($this->translator->get('common.back', $lang), 'm:bot');

        $this->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showWelcomeImageMenu(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }

        $s = $this->startScreenRepo->getSettings();
        $enabled = ((int) ($s['image_enabled'] ?? 1)) === 1;
        $hasImg = is_string($s['current_image_file_id'] ?? null) && $s['current_image_file_id'] !== '';
        $hasDef = is_string($s['default_image_file_id'] ?? null) && $s['default_image_file_id'] !== '';

        $text = $this->translator->get('ss.img_title', $lang, [
            'img_status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'has_img' => $this->translator->get($hasImg ? 'common.on' : 'common.off', $lang),
            'has_def' => $this->translator->get($hasDef ? 'common.on' : 'common.off', $lang),
        ]);

        $kb = Keyboard::make()
            ->row([Keyboard::btn($this->translator->get('ss.btn_view_img', $lang), 'ss:iv')])
            ->row([
                Keyboard::btn($this->translator->get('ss.btn_upload_img', $lang), 'ss:iu'),
                Keyboard::btn($this->translator->get('ss.btn_replace_img', $lang), 'ss:ir'),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ss.btn_remove_img', $lang), 'ss:id'),
                Keyboard::btn($this->translator->get('ss.btn_restore_img', $lang), 'ss:irst'),
            ])
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('ss.btn_toggle_img', $lang), 'ss:itgl')])
            ->back($this->translator->get('common.back', $lang), 'ss:hub');

        $this->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function viewCurrentWelcomeImage(int $userId, int $chatId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($this->translator->get('bot.super_only', $lang), $lang));
            return;
        }
        $s = $this->startScreenRepo->getSettings();
        $fileId = is_string($s['current_image_file_id'] ?? null) ? $s['current_image_file_id'] : '';
        if ($fileId === '') {
            $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($this->translator->get('ss.no_image', $lang), $lang));
            return;
        }
        $res = $this->bot->sendPhoto($chatId, $fileId, MessageFormatter::applyDirection($this->translator->get('ss.btn_image_menu', $lang), $lang));
        if (($res['ok'] ?? false) !== true) {
            $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($this->translator->get('ss.no_image', $lang), $lang));
        }
    }

    public function showStartLocalePicker(int $userId, int $chatId, ?int $messageId, string $target, string $lang, ?int $buttonId = null): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }

        $promptKey = match ($target) {
            'desc' => 'ss.pick_lang_desc',
            'btn' => 'ss.pick_lang_btn',
            default => 'ss.pick_lang_title',
        };
        $backData = ($target === 'btn' && $buttonId !== null) ? "ss:bd:{$buttonId}" : 'ss:hub';

        $kb = Keyboard::make();
        $row = [];
        foreach (Translator::LABELS as $code => $label) {
            $cb = match ($target) {
                'desc' => "ss:ed:{$code}",
                'btn' => "ss:ebl:{$buttonId}:{$code}",
                default => "ss:et:{$code}",
            };
            $row[] = Keyboard::btn($label, $cb);
            if (count($row) === 2) {
                $kb->row($row);
                $row = [];
            }
        }
        if ($row !== []) {
            $kb->row($row);
        }
        $kb->back($this->translator->get('common.back', $lang), $backData);

        $this->render($chatId, $messageId, $this->translator->get($promptKey, $lang), $kb, $lang);
    }

    public function showStartButtonsList(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }

        $buttons = $this->startScreenRepo->listButtons(false);
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('ss.btn_add_url', $lang), 'ss:bau')]);
        foreach ($buttons as $btn) {
            $id = (int) $btn['id'];
            $icon = MessageFormatter::toggleIcon(((int) ($btn['is_enabled'] ?? 1)) === 1);
            $label = $this->resolveStartButtonLabel($btn, $lang);
            $kb->row([Keyboard::btn("{$icon} {$label}", "ss:bd:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'ss:hub');

        $this->render($chatId, $messageId, $this->translator->get('ss.buttons_title', $lang), $kb, $lang);
    }

    public function showStartButtonDetail(int $userId, int $buttonId, int $chatId, ?int $messageId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }

        $btn = $this->startScreenRepo->getButton($buttonId);
        if ($btn === null) {
            $this->showStartButtonsList($userId, $chatId, $messageId, $lang);
            return;
        }

        $enabled = ((int) ($btn['is_enabled'] ?? 1)) === 1;
        $isUrl = ($btn['button_type'] ?? '') === 'url';

        $text = $this->translator->get('ss.btn_detail_title', $lang, [
            'slot' => InputSanitizer::escapeHtml((string) ($btn['slot_key'] ?? '')),
            'type' => $this->translator->get($isUrl ? 'ss.type_url' : 'ss.type_callback', $lang),
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'target' => InputSanitizer::escapeHtml((string) ($btn['action_value'] ?? '')),
        ]);

        $kb = Keyboard::make()
            ->row([Keyboard::btn($this->translator->get('ss.btn_edit_label', $lang), "ss:bl:{$buttonId}")]);
        if ($isUrl) {
            $kb->row([Keyboard::btn($this->translator->get('ss.btn_edit_url', $lang), "ss:ebu:{$buttonId}")]);
        }
        $kb->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('ss.btn_toggle_btn', $lang), "ss:bt:{$buttonId}")]);
        if ($isUrl) {
            $kb->row([Keyboard::btn($this->translator->get('ss.btn_delete_btn', $lang), "ss:bdel:{$buttonId}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'ss:btns');

        $this->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showStartRestoreConfirm(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }

        $kb = Keyboard::make()->row([
            Keyboard::btn($this->translator->get('common.confirm', $lang), 'ss:rstc'),
            Keyboard::btn($this->translator->get('common.cancel', $lang), 'ss:hub'),
        ]);
        $this->render($chatId, $messageId, $this->translator->get('ss.restore_confirm', $lang), $kb, $lang);
    }

    public function showGlobalStats(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->render($chatId, $messageId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }
        $stats = $this->statsRepo->globalStats();
        $text = $this->translator->get('stats.global', $lang, $stats);

        $kb = Keyboard::make()
            ->row([Keyboard::btn($this->translator->get('common.refresh', $lang), 'm:stats')])
            ->back($this->translator->get('common.back', $lang), 'm:home');

        $this->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showHelp(int $chatId, ?int $messageId, string $lang): void
    {
        $kb = Keyboard::make();
        if ($this->devChannelRepo !== null) {
            $dcBtn = $this->devChannelRepo->getButtonFor('help', $lang, $this->translator);
            if ($dcBtn !== null) {
                $kb->row([Keyboard::url($dcBtn['label'], $dcBtn['url'])]);
            }
        }
        $kb->back($this->translator->get('common.back', $lang), 'm:home');
        $this->render($chatId, $messageId, $this->translator->get('help.text', $lang), $kb, $lang);
    }
}
