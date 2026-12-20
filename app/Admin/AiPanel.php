<?php

declare(strict_types=1);

namespace App\Admin;

use App\AI\AIManager;
use App\Database\Repositories\AiRepository;
use App\Database\Repositories\GroupRepository;
use App\Languages\Translator;
use App\Security\InputSanitizer;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Telegram-native AI Management Center:
 *  - User-owned encrypted multi-key management (Gemini, Groq, OpenRouter)
 *  - Key validation, dynamic model selection, default/fallback chain, deletion confirm
 *  - Per-group AI settings, Modes A/B/C/D, strictness, categories, personality/rules, authorized users
 */
final class AiPanel
{
    public function __construct(
        private readonly AdminPanel $adminPanel,
        private readonly AIManager $aiManager,
        private readonly AiRepository $aiRepo,
        private readonly GroupRepository $groupRepo,
        private readonly Translator $translator
    ) {}

    public function showAiHome(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $keys = $this->aiRepo->listUserKeys($userId);
        $text = $this->translator->get('ai.title', $lang, ['keys_count' => count($keys)]);
        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('ai.btn_keys', $lang), 'ai:keys:1'),
                Keyboard::btn($this->translator->get('ai.btn_add_key', $lang), 'ai:add'),
            ])
            ->row([Keyboard::btn($this->translator->get('ai.btn_groups', $lang), 'ai:grp:1')])
            ->back($this->translator->get('common.back', $lang), 'm:home');
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showUserKeys(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $keys = $this->aiRepo->listUserKeys($userId);
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('ai.btn_add_key', $lang), 'ai:add')]);
        if ($keys === []) {
            $kb->back($this->translator->get('common.back', $lang), 'm:ai');
            $this->adminPanel->render($chatId, $messageId, $this->translator->get('ai.keys_empty', $lang), $kb, $lang);
            return;
        }

        foreach (array_slice($keys, 0, 15) as $k) {
            $id = (int) $k['id'];
            $icon = ((int) $k['is_enabled'] === 1) ? '✅' : '⛔';
            $star = ((int) $k['is_default'] === 1) ? '⭐ ' : '';
            $label = "{$icon} {$star}" . strtoupper((string) $k['provider_slug']) . " •••{$k['key_last4']}";
            $kb->row([Keyboard::btn($label, "ai:k:{$id}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'm:ai');
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ai.keys_title', $lang), $kb, $lang);
    }

    public function showProviderPicker(int $chatId, ?int $messageId, string $lang): void
    {
        $kb = Keyboard::make();
        foreach ($this->aiManager->getEnabledProviders() as $slug => $provider) {
            $kb->row([Keyboard::btn("➕ {$provider->label()}", "ai:ap:{$slug}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), 'ai:keys:1');
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ai.choose_provider', $lang), $kb, $lang);
    }

    public function showKeyDetail(int $keyId, int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $meta = $this->aiRepo->getUserKeyMeta($keyId, $userId);
        if ($meta === null) {
            $this->showUserKeys($userId, $chatId, $messageId, $lang);
            return;
        }

        $text = $this->translator->get('ai.key_detail', $lang, [
            'label' => InputSanitizer::escapeHtml((string) $meta['label']),
            'provider' => strtoupper((string) $meta['provider_slug']),
            'last4' => (string) $meta['key_last4'],
            'enabled' => MessageFormatter::toggleIcon((int) $meta['is_enabled'] === 1),
            'default' => MessageFormatter::toggleIcon((int) $meta['is_default'] === 1),
            'fallback' => MessageFormatter::toggleIcon((int) $meta['is_fallback'] === 1),
            'model' => InputSanitizer::escapeHtml((string) ($meta['preferred_model'] ?: 'auto')),
            'test_status' => (string) $meta['last_test_status'],
            'reqs' => (int) $meta['total_requests'],
            'fails' => (int) $meta['failed_requests'],
        ]);

        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('ai.btn_test', $lang), "ai:kt:{$keyId}"),
                Keyboard::btn($this->translator->get('ai.btn_models', $lang), "ai:km:{$keyId}"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ai.btn_toggle', $lang), "ai:ktg:{$keyId}"),
                Keyboard::btn($this->translator->get('ai.btn_default', $lang), "ai:kdf:{$keyId}"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ai.btn_fallback', $lang), "ai:kfb:{$keyId}"),
                Keyboard::btn($this->translator->get('ai.btn_delete', $lang), "ai:kd:{$keyId}"),
            ])
            ->back($this->translator->get('common.back', $lang), 'ai:keys:1');

        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showKeyDeleteConfirm(int $keyId, int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $meta = $this->aiRepo->getUserKeyMeta($keyId, $userId);
        if ($meta === null) {
            $this->showUserKeys($userId, $chatId, $messageId, $lang);
            return;
        }
        $text = $this->translator->get('ai.delete_confirm', $lang, ['label' => InputSanitizer::escapeHtml((string) $meta['label'])]);
        $kb = Keyboard::make()->row([
            Keyboard::btn($this->translator->get('common.confirm', $lang), "ai:kdc:{$keyId}"),
            Keyboard::btn($this->translator->get('common.cancel', $lang), "ai:k:{$keyId}"),
        ]);
        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showModelPicker(int $keyId, int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $models = $this->aiManager->listModelsForKey($keyId, $userId);
        $kb = Keyboard::make();
        if ($models === []) {
            $kb->back($this->translator->get('common.back', $lang), "ai:k:{$keyId}");
            $this->adminPanel->render($chatId, $messageId, $this->translator->get('ai.models_empty', $lang), $kb, $lang);
            return;
        }

        foreach (array_slice($models, 0, 12) as $idx => $modelId) {
            $kb->row([Keyboard::btn($modelId, "ai:kms:{$keyId}:{$idx}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "ai:k:{$keyId}");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ai.models_title', $lang), $kb, $lang);
    }

    public function showGroupAi(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $group = $this->groupRepo->find($groupId) ?? [];
        $s = $this->aiRepo->getGroupSettings($groupId);
        $assign = $this->aiRepo->getGroupAssignment($groupId);
        $enabled = (int) ($s['is_enabled'] ?? 0) === 1;
        $mode = (string) ($s['mode'] ?? 'admin_requested');
        $strictness = (string) ($s['strictness'] ?? 'balanced');
        $aiLang = (string) ($s['response_language'] ?? $group['language_code'] ?? 'ar');

        $text = $this->translator->get('ga.title', $lang, [
            'group' => InputSanitizer::escapeHtml((string) ($group['title'] ?? $groupId)),
            'status' => $this->translator->get($enabled ? 'common.enabled' : 'common.disabled', $lang),
            'mode' => $this->translator->get("ga.mode_{$mode}", $lang),
            'provider' => !empty($assign['provider_slug']) ? strtoupper((string) $assign['provider_slug']) : $this->translator->get('common.none', $lang),
            'model' => InputSanitizer::escapeHtml((string) (!empty($assign['model_id']) ? $assign['model_id'] : $this->translator->get('common.none', $lang))),
            'strictness' => $this->translator->get("ga.str_{$strictness}", $lang),
            'conf' => (int) round(((float) ($s['min_confidence'] ?? 0.75)) * 100),
            'lang' => Translator::LABELS[$aiLang] ?? strtoupper($aiLang),
        ]);

        $kb = Keyboard::make()
            ->row([Keyboard::btn(MessageFormatter::toggleIcon($enabled) . ' ' . $this->translator->get('ga.btn_toggle_ai', $lang), "ga:{$groupId}:tgl")])
            ->row([Keyboard::btn($this->translator->get('ga.btn_assign_me', $lang), "ga:{$groupId}:own")])
            ->row([
                Keyboard::btn($this->translator->get('ga.btn_mode', $lang), "ga:{$groupId}:mdm"),
                Keyboard::btn($this->translator->get('ga.btn_strictness', $lang), "ga:{$groupId}:stm"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ga.btn_provider', $lang), "ga:{$groupId}:prm"),
                Keyboard::btn($this->translator->get('ga.btn_categories', $lang), "ga:{$groupId}:ctm"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ga.btn_personality', $lang), "ga:{$groupId}:pem"),
                Keyboard::btn($this->translator->get('ga.btn_mods', $lang), "ga:{$groupId}:mds"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:hub");

        $this->adminPanel->render($chatId, $messageId, $text, $kb, $lang);
    }

    public function showGroupAiModes(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $modes = ['autonomous', 'admin_requested', 'selected_moderators', 'hybrid'];
        $s = $this->aiRepo->getGroupSettings($groupId);
        $curr = (string) ($s['mode'] ?? 'admin_requested');
        $kb = Keyboard::make();
        foreach ($modes as $m) {
            $mark = ($m === $curr) ? '🔘 ' : '';
            $kb->row([Keyboard::btn($mark . $this->translator->get("ga.mode_{$m}", $lang), "ga:{$groupId}:m:{$m}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:ai");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ga.btn_mode', $lang), $kb, $lang);
    }

    public function showGroupAiStrictness(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $s = $this->aiRepo->getGroupSettings($groupId);
        $curr = (string) ($s['strictness'] ?? 'balanced');
        $kb = Keyboard::make();
        foreach (['lenient', 'balanced', 'strict'] as $st) {
            $mark = ($st === $curr) ? '🔘 ' : '';
            $kb->row([Keyboard::btn($mark . $this->translator->get("ga.str_{$st}", $lang), "ga:{$groupId}:s:{$st}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:ai");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ga.btn_strictness', $lang), $kb, $lang);
    }

    public function showGroupAiProviders(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $kb = Keyboard::make();
        foreach ($this->aiManager->getEnabledProviders() as $slug => $prov) {
            $kb->row([Keyboard::btn($prov->label(), "ga:{$groupId}:p:{$slug}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:ai");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ai.choose_provider', $lang), $kb, $lang);
    }

    public function showGroupAiCategories(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $s = $this->aiRepo->getGroupSettings($groupId);
        $kb = Keyboard::make();
        foreach (['insults', 'spam', 'scam', 'hate', 'nsfw', 'offtopic'] as $cat) {
            $on = (int) ($s["mod_{$cat}"] ?? 0) === 1;
            $kb->row([Keyboard::btn(MessageFormatter::toggleIcon($on) . ' ' . $this->translator->get("ga.cat_{$cat}", $lang), "ga:{$groupId}:c:{$cat}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:ai");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ga.cat_title', $lang), $kb, $lang);
    }

    public function showGroupAiPersonality(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $kb = Keyboard::make()
            ->row([
                Keyboard::btn($this->translator->get('ga.btn_edit_pers', $lang), "ga:{$groupId}:e:pers"),
                Keyboard::btn($this->translator->get('ga.btn_edit_rules', $lang), "ga:{$groupId}:e:rules"),
            ])
            ->row([
                Keyboard::btn($this->translator->get('ga.btn_edit_topics', $lang), "ga:{$groupId}:e:top"),
                Keyboard::btn($this->translator->get('ga.btn_edit_proh', $lang), "ga:{$groupId}:e:proh"),
            ])
            ->back($this->translator->get('common.back', $lang), "g:{$groupId}:ai");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ga.btn_personality', $lang), $kb, $lang);
    }

    public function showGroupAiModerators(int $groupId, int $chatId, ?int $messageId, string $lang): void
    {
        $list = $this->aiRepo->listAiPermissions($groupId);
        $kb = Keyboard::make()->row([Keyboard::btn($this->translator->get('common.add', $lang), "ga:{$groupId}:e:amod")]);
        foreach (array_slice($list, 0, 12) as $row) {
            $uid = (int) $row['user_id'];
            $name = trim((string) ($row['first_name'] ?? $uid));
            $kb->row([Keyboard::btn("🗑 {$name} ({$uid})", "ga:{$groupId}:rm:{$uid}")]);
        }
        $kb->back($this->translator->get('common.back', $lang), "g:{$groupId}:ai");
        $this->adminPanel->render($chatId, $messageId, $this->translator->get('ga.btn_mods', $lang), $kb, $lang);
    }
}
