<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Admin\AdminPanel;
use App\Admin\AiPanel;
use App\Admin\GroupPanel;
use App\Admin\UserManagement;
use App\Admin\V3AdminPanel;
use App\AI\AIManager;
use App\AI\PrivateAssistant;
use App\Database\Repositories\AiRepository;
use App\Database\Repositories\AutoReplyRepository;
use App\Database\Repositories\BroadcastRepository;
use App\Database\Repositories\DevChannelRepository;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\MandatorySubRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\SocialAiRepository;
use App\Database\Repositories\StartScreenRepository;
use App\Database\Repositories\UserRepository;
use App\Languages\Translator;
use App\Security\Authorization;
use App\Security\Crypto;
use App\Security\InputSanitizer;
use App\Security\RateLimiter;
use App\Services\BroadcastService;
use App\Services\ConversationService;
use App\Services\MandatorySubMiddleware;
use App\Services\WelcomeService;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;

/**
 * Handles ALL private Telegram chats with the bot:
 *  - Main inline administration menu (/start or any menu trigger)
 *  - Stateful multi-step input wizards (API keys, words, domains, rules, templates, lookups)
 *  - Private AI Assistant for natural-language group configuration
 */
final class PrivateHandler
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly UserRepository $userRepo,
        private readonly GroupRepository $groupRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly StartScreenRepository $startScreenRepo,
        private readonly AiRepository $aiRepo,
        private readonly AIManager $aiManager,
        private readonly PrivateAssistant $privateAssistant,
        private readonly ConversationService $conversation,
        private readonly AdminPanel $adminPanel,
        private readonly GroupPanel $groupPanel,
        private readonly AiPanel $aiPanel,
        private readonly UserManagement $userMgmt,
        private readonly Authorization $auth,
        private readonly RateLimiter $rateLimiter,
        private readonly Translator $translator,
        private readonly V3AdminPanel $v3Panel,
        private readonly MandatorySubMiddleware $msubMiddleware,
        private readonly MandatorySubRepository $msubRepo,
        private readonly BroadcastRepository $bcRepo,
        private readonly BroadcastService $bcService,
        private readonly AutoReplyRepository $arRepo,
        private readonly DevChannelRepository $dcRepo,
        private readonly ?SocialAiRepository $socialRepo = null
    ) {}

    /**
     * @param array<string, mixed> $message
     */
    public function handle(array $message): void
    {
        $from = $message['from'] ?? [];
        $userId = (int) ($from['id'] ?? 0);
        $chatId = (int) ($message['chat']['id'] ?? 0);
        $msgId = (int) ($message['message_id'] ?? 0);
        if ($userId <= 0 || $chatId <= 0) {
            return;
        }

        $this->userRepo->upsertFromTelegram($from);
        $this->userRepo->touchLastPrivate($userId);
        $lang = $this->translator->normalizeLang($this->userRepo->getLanguage($userId));

        if (!$this->auth->isSuperAdmin($userId) && $this->userRepo->isBotBanned($userId)) {
            $this->bot->sendMessage($chatId, $this->translator->get('common.unauthorized', $lang));
            return;
        }

        if (!$this->rateLimiter->allow("priv:{$userId}", 30, 60)) {
            return;
        }

        // Enforce mandatory subscription for non-super-admins on all private interactions
        if (!$this->msubMiddleware->enforcePrivate($userId, $chatId, $lang)) {
            return;
        }

        $text = trim((string) ($message['text'] ?? ''));

        // Handle /start, /help, /admin commands (always clear stale wizard state)
        if ($text !== '' && preg_match('#^/(start|menu|admin|panel|settings|help)(@\w+)?(\s|$)#i', $text, $cmdMatch)) {
            $cmd = strtolower($cmdMatch[1]);
            $this->conversation->clear($userId);

            if ($cmd === 'help') {
                $this->adminPanel->showHelp($chatId, null, $lang);
                return;
            }

            if ($cmd === 'start') {
                // Welcome image appears STRICTLY on private /start only
                $this->adminPanel->showStartScreen($userId, $chatId, $lang);
                return;
            }

            // /admin, /panel, /settings, /menu: ALWAYS verify authorization server-side
            $isAuthorized = $this->auth->isSuperAdmin($userId)
                || $this->groupRepo->countAccessibleGroups($userId, false) > 0;
            if (!$isAuthorized) {
                $this->bot->sendMessage($chatId, $this->translator->get('common.unauthorized', $lang));
                return;
            }

            $this->adminPanel->showMainMenu($userId, $chatId, null, $lang);
            return;
        }

        // Check active multi-step conversation state (including photo-only uploads without text)
        $state = $this->conversation->get($userId);
        if ($state !== null) {
            $this->handleStateInput($userId, $chatId, $msgId, $text, $message, $state, $lang);
            return;
        }

        // Non-command private text goes to the Private AI Assistant
        if ($text !== '' && !str_starts_with($text, '/')) {
            $this->privateAssistant->handleMessage($userId, $chatId, $text, $lang);
            return;
        }

        $this->adminPanel->showMainMenu($userId, $chatId, null, $lang);
    }

    /**
     * @param array<string, mixed> $message
     * @param array{state_key: string, chat_id: int|null, context: array<string, mixed>} $state
     */
    private function handleStateInput(int $userId, int $chatId, int $msgId, string $text, array $message, array $state, string $lang): void
    {
        $key = $state['state_key'];
        $groupId = $state['chat_id'];
        $ctx = $state['context'];
        $this->conversation->clear($userId);

        // Verify authorization whenever state targets a group
        if ($groupId !== null && !$this->auth->canManageGroup($groupId, $userId)) {
            $this->bot->sendMessage($chatId, $this->translator->get('common.unauthorized', $lang));
            return;
        }

        // Super-admin Telegram photo upload for the private /start welcome image
        if ($key === 'ss_upload_img') {
            if (!$this->auth->isSuperAdmin($userId)) {
                $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                return;
            }
            $fileId = $this->extractValidTelegramPhotoId($message);
            if ($fileId === null) {
                $this->bot->sendMessage($chatId, $this->translator->get('ss.invalid_photo', $lang));
                $this->adminPanel->showWelcomeImageMenu($userId, $chatId, null, $lang);
                return;
            }
            $this->startScreenRepo->setCurrentImage($fileId, $userId);
            $this->bot->sendMessage($chatId, $this->translator->get('ss.image_updated', $lang));
            $this->adminPanel->showWelcomeImageMenu($userId, $chatId, null, $lang);
            return;
        }

        // Super-admin Broadcast compose step accepts text, photo, video, document, or forwarded messages
        if ($key === 'bc_compose') {
            if (!$this->auth->isSuperAdmin($userId)) {
                $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                return;
            }
            $this->handleBroadcastCompose($userId, $chatId, $message, $ctx, $lang);
            return;
        }

        // Super-admin Mandatory Subscription source capture accepts text, URL, chat ID, OR forwarded messages (even without text)
        if ($key === 'ms_add_ch' || $key === 'ms_add_gr') {
            if (!$this->auth->isSuperAdmin($userId)) {
                $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                return;
            }
            $this->handleMandatorySubCapture($userId, $chatId, $message, $key === 'ms_add_gr' ? 'group' : 'channel', $lang);
            return;
        }

        // Group Welcome/Goodbye media upload accepts photo, video, animation, document, or sticker
        if ($key === 'wel_media') {
            if ($groupId === null) {
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;
            }
            $extracted = $this->extractWelcomeMedia($message);
            if ($extracted === null) {
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                $this->groupPanel->showWelcome($groupId, $chatId, null, $lang);
                return;
            }
            $this->settingsRepo->updateWelcome($groupId, [
                'media_type' => $extracted['type'],
                'media_file_id' => $extracted['file_id'],
            ]);
            $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
            $this->groupPanel->showWelcome($groupId, $chatId, null, $lang);
            return;
        }

        // All remaining wizard states require text input
        if ($text === '') {
            $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
            return;
        }

        switch ($key) {
            case 'add_api_key':
                // SECURITY: immediately delete the user's message containing their raw API key!
                $this->bot->deleteMessage($chatId, $msgId);
                $provider = strtolower((string) ($ctx['provider'] ?? 'gemini'));
                $rawKey = trim($text);
                if (strlen($rawKey) < 12 || strlen($rawKey) > 256 || preg_match('/\s/', $rawKey)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                    return;
                }
                $keyId = $this->aiRepo->addKey($userId, $provider, $rawKey);
                $isValid = $this->aiManager->testUserKey($keyId, $userId);
                $mask = Crypto::maskSecret($rawKey);
                $statusMsg = $this->translator->get('ai.key_saved', $lang, ['mask' => $mask]) . "\n"
                    . $this->translator->get($isValid ? 'ai.test_valid' : 'ai.test_invalid', $lang);
                $this->bot->sendMessage($chatId, $statusMsg);
                $this->aiPanel->showKeyDetail($keyId, $userId, $chatId, null, $lang);
                return;

            case 'add_banned_word':
                if ($groupId !== null && $this->settingsRepo->addBannedWord($groupId, $text, $userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->groupPanel->showBannedWords($groupId, $chatId, null, $lang);
                } else {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                }
                return;

            case 'add_domain':
                $domType = ($ctx['type'] ?? 'allow') === 'block' ? 'block' : 'allow';
                if ($groupId !== null && $this->settingsRepo->addDomain($groupId, $domType, $text, $userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->groupPanel->showDomains($groupId, $domType, $chatId, null, $lang);
                } else {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                }
                return;

            case 'add_custom_rule':
                if ($groupId !== null) {
                    $parts = array_map('trim', explode('|', $text));
                    if (count($parts) >= 4) {
                        $ok = $this->settingsRepo->addCustomRule(
                            $groupId,
                            $parts[0],
                            strtolower($parts[1]),
                            $parts[2],
                            strtolower($parts[3]),
                            $userId,
                            $parts[4] ?? null
                        );
                        $this->bot->sendMessage($chatId, $this->translator->get($ok ? 'common.saved' : 'common.invalid_input', $lang));
                        $this->groupPanel->showRules($groupId, $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;

            case 'set_log_channel':
                if ($groupId !== null) {
                    if (trim($text) === '0') {
                        $this->groupRepo->setLogChannel($groupId, null);
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    } elseif (preg_match('/^-100\d{5,20}$/', trim($text))) {
                        $this->groupRepo->setLogChannel($groupId, (int) trim($text));
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    } else {
                        $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                    }
                    $this->groupPanel->showGroupHub($groupId, $chatId, null, $lang);
                }
                return;

            case 'cap_cq':
                if ($groupId !== null && str_contains($text, '|')) {
                    [$q, $a] = array_map('trim', explode('|', $text, 2));
                    if ($q !== '' && $a !== '') {
                        $this->settingsRepo->updateCaptchaField($groupId, 'custom_question', $q);
                        $this->settingsRepo->updateCaptchaField($groupId, 'custom_answer', $a);
                        $this->settingsRepo->updateCaptchaField($groupId, 'captcha_type', 'custom_question');
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                        $this->groupPanel->showCaptcha($groupId, $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;

            case 'cap_cm':
                if ($groupId !== null) {
                    $this->settingsRepo->updateCaptchaField($groupId, 'custom_message', InputSanitizer::cleanText($text, 1000));
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->groupPanel->showCaptcha($groupId, $chatId, null, $lang);
                }
                return;

            case 'cap_cb':
                if ($groupId !== null) {
                    $this->settingsRepo->updateCaptchaField($groupId, 'button_label', InputSanitizer::cleanText($text, 80));
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->groupPanel->showCaptcha($groupId, $chatId, null, $lang);
                }
                return;

            case 'wel_msg':
                if ($groupId !== null) {
                    $this->settingsRepo->updateWelcome($groupId, ['message_template' => InputSanitizer::cleanText($text, 2000)]);
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->groupPanel->showWelcome($groupId, $chatId, null, $lang);
                }
                return;

            case 'gb_msg':
                if ($groupId !== null) {
                    $this->settingsRepo->updateGoodbye($groupId, ['message_template' => InputSanitizer::cleanText($text, 2000)]);
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->groupPanel->showWelcome($groupId, $chatId, null, $lang);
                }
                return;

            case 'wel_var':
            case 'gb_var':
                if ($groupId !== null) {
                    $clean = InputSanitizer::cleanText($text, 2000);
                    if ($clean === '') {
                        $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                        $this->groupPanel->showWelcome($groupId, $chatId, null, $lang);
                        return;
                    }
                    $isGb = $key === 'gb_var';
                    $cfg = $isGb ? $this->settingsRepo->getGoodbye($groupId) : $this->settingsRepo->getWelcome($groupId);
                    $vars = WelcomeService::decodeVariations(is_string($cfg['variations_json'] ?? null) ? $cfg['variations_json'] : null);
                    if (count($vars) >= 15) {
                        $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                    } else {
                        $vars[] = $clean;
                        $json = (string) json_encode($vars, JSON_UNESCAPED_UNICODE);
                        if ($isGb) {
                            $this->settingsRepo->updateGoodbye($groupId, ['variations_json' => $json]);
                        } else {
                            $this->settingsRepo->updateWelcome($groupId, ['variations_json' => $json]);
                        }
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    }
                    $this->groupPanel->showWelcome($groupId, $chatId, null, $lang);
                }
                return;

            case 'wel_btn':
                if ($groupId !== null && str_contains($text, '|')) {
                    [$label, $url] = array_map('trim', explode('|', $text, 2));
                    if ($label !== '' && InputSanitizer::isSafeHttpUrl($url)) {
                        $wel = $this->settingsRepo->getWelcome($groupId);
                        $rows = !empty($wel['buttons_json']) ? json_decode((string) $wel['buttons_json'], true) : [];
                        if (!is_array($rows)) {
                            $rows = [];
                        }
                        $rows[] = [['text' => mb_substr($label, 0, 40, 'UTF-8'), 'url' => $url]];
                        $this->settingsRepo->updateWelcome($groupId, ['buttons_json' => json_encode($rows, JSON_UNESCAPED_UNICODE)]);
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                        $this->groupPanel->showWelcome($groupId, $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;

            case 'ga_pers':
            case 'ga_rules':
            case 'ga_top':
            case 'ga_proh':
                if ($groupId !== null) {
                    $colMap = ['ga_pers' => 'personality', 'ga_rules' => 'custom_rules', 'ga_top' => 'allowed_topics', 'ga_proh' => 'prohibited_content'];
                    $this->aiRepo->updateGroupField($groupId, $colMap[$key], InputSanitizer::cleanText($text, 1500));
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->aiPanel->showGroupAi($groupId, $chatId, null, $lang);
                }
                return;

            case 'ga_amod':
                if ($groupId !== null && ctype_digit(trim($text))) {
                    $targetId = (int) trim($text);
                    $this->aiRepo->grantAiPermission($groupId, $targetId, $userId, false);
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->aiPanel->showGroupAiModerators($groupId, $chatId, null, $lang);
                    return;
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;

            case 'user_lookup':
                if ($groupId !== null) {
                    $targetId = $this->resolveUserId($text);
                    if ($targetId > 0) {
                        $this->userMgmt->showUserProfile($groupId, $targetId, $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;

            case 'user_add_mod':
                if ($groupId !== null) {
                    $targetId = $this->resolveUserId($text);
                    if ($targetId > 0) {
                        $this->groupRepo->addModerator($groupId, $targetId, $userId, true);
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                        $this->userMgmt->showList($groupId, 'mod', $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;

            case 'user_add_trusted':
                if ($groupId !== null) {
                    $targetId = $this->resolveUserId($text);
                    if ($targetId > 0) {
                        $this->groupRepo->addExemption($groupId, $targetId, 'trusted', $userId);
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                        $this->userMgmt->showList($groupId, 'tru', $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                return;
            case 'ss_title':
            case 'ss_desc':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $targetLang = $this->translator->normalizeLang((string) ($ctx['lang'] ?? 'ar'));
                $field = $key === 'ss_desc' ? 'description' : 'title';
                $value = trim($text) === '-' ? null : $text;
                $this->startScreenRepo->setLocaleField($targetLang, $field, $value, $userId);
                $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                $this->adminPanel->showStartScreenHub($userId, $chatId, null, $lang);
                return;

            case 'ss_btn_label':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $btnId = (int) ($ctx['btn_id'] ?? 0);
                $targetLang = $this->translator->normalizeLang((string) ($ctx['lang'] ?? 'ar'));
                $value = trim($text) === '-' ? null : $text;
                $ok = $btnId > 0 && $this->startScreenRepo->updateButtonLabel($btnId, $targetLang, $value, $userId);
                $this->bot->sendMessage($chatId, $this->translator->get($ok ? 'common.saved' : 'common.invalid_input', $lang));
                if ($btnId > 0) {
                    $this->adminPanel->showStartButtonDetail($userId, $btnId, $chatId, null, $lang);
                }
                return;

            case 'ss_btn_url':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $btnId = (int) ($ctx['btn_id'] ?? 0);
                $ok = $btnId > 0 && $this->startScreenRepo->updateButtonUrl($btnId, $text, $userId);
                $this->bot->sendMessage($chatId, $this->translator->get($ok ? 'common.saved' : 'common.invalid_input', $lang));
                if ($btnId > 0) {
                    $this->adminPanel->showStartButtonDetail($userId, $btnId, $chatId, null, $lang);
                }
                return;

            case 'ss_add_url_btn':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                if (str_contains($text, '|')) {
                    [$label, $url] = array_map('trim', explode('|', $text, 2));
                    $createdId = $this->startScreenRepo->addCustomUrlButton($label, $lang, $url, $userId);
                    if ($createdId !== null) {
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                        $this->adminPanel->showStartButtonsList($userId, $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                $this->adminPanel->showStartButtonsList($userId, $chatId, null, $lang);
                return;

            case 'ms_add_wb':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                if (str_contains($text, '|')) {
                    [$title, $url] = array_map('trim', explode('|', $text, 2));
                    if ($this->msubRepo->addSource('website', null, null, $title, $url, $userId, true, true) !== null) {
                        $this->bot->sendMessage($chatId, $this->translator->get('ms.added', $lang));
                        $this->v3Panel->showMandatorySubHub($userId, $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                $this->v3Panel->showMandatorySubHub($userId, $chatId, null, $lang);
                return;

            case 'ms_msg':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $rawJson = $this->settingsRepo->getBotSetting('mandatory_sub_message_json', '{}') ?? '{}';
                $map = json_decode($rawJson, true);
                if (!is_array($map)) {
                    $map = [];
                }
                $map[$lang] = InputSanitizer::cleanText($text, 1000);
                $this->settingsRepo->setBotSetting('mandatory_sub_message_json', (string) json_encode($map, JSON_UNESCAPED_UNICODE), $userId, 'json');
                $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                $this->v3Panel->showMandatorySubHub($userId, $chatId, null, $lang);
                return;

            case 'bc_selected_ids':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                preg_match_all('/\b\d{5,20}\b/', $text, $matches);
                $ids = array_values(array_unique(array_map('intval', $matches[0] ?? [])));
                if ($ids === []) {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                    $this->v3Panel->showBroadcastHub($userId, $chatId, null, $lang);
                    return;
                }
                $this->conversation->set($userId, 'bc_compose', null, ['scope' => 'selected_users', 'target_ids' => $ids]);
                $kb = Keyboard::make()->back($this->translator->get('common.cancel', $lang), 'bc:hub');
                $this->bot->sendMessage($chatId, $this->translator->get('bc.prompt_content', $lang), ['reply_markup' => $kb->toArray()]);
                return;

            case 'dc_set':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $clean = trim($text);
                $username = null;
                $url = null;
                if (str_starts_with($clean, 'https://') || str_starts_with($clean, 'http://')) {
                    $url = $clean;
                    if (preg_match('#^https?://t\.me/([A-Za-z0-9_]{3,64})#i', $clean, $um)) {
                        $username = $um[1];
                    }
                } else {
                    $username = ltrim($clean, '@');
                    if (!preg_match('/^[A-Za-z0-9_]{3,64}$/', $username)) {
                        $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                        $this->v3Panel->showDevChannelHub($userId, $chatId, null, $lang);
                        return;
                    }
                }
                $ok = $this->dcRepo->setChannel($username, $url, $userId);
                $this->bot->sendMessage($chatId, $this->translator->get($ok ? 'common.saved' : 'common.invalid_input', $lang));
                $this->v3Panel->showDevChannelHub($userId, $chatId, null, $lang);
                return;

            case 'dc_lbl':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $targetLang = $this->translator->normalizeLang((string) ($ctx['lang'] ?? $lang));
                $this->dcRepo->setLabel($targetLang, trim($text) === '-' ? null : $text, $userId);
                $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                $this->v3Panel->showDevChannelHub($userId, $chatId, null, $lang);
                return;

            case 'ad_add_admin':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $targetId = $this->resolveUserId($text);
                if ($targetId > 0) {
                    $this->userRepo->setGlobalAdmin($targetId, true);
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                } else {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                }
                $this->v3Panel->showGlobalAdmins($userId, $chatId, null, $lang);
                return;

            case 'ad_ban_user':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $parts = preg_split('/\s+/', trim($text), 2) ?: [];
                $targetId = $this->resolveUserId($parts[0] ?? '');
                $reason = isset($parts[1]) ? InputSanitizer::cleanText($parts[1], 240) : null;
                if ($targetId > 0 && !$this->auth->isSuperAdmin($targetId)) {
                    $this->userRepo->setBotBanned($targetId, true, $reason);
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                } else {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                }
                $this->v3Panel->showBannedUsers($userId, $chatId, null, $lang);
                return;

            case 'ad_lookup_user':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $targetId = $this->resolveUserId($text);
                $user = $targetId > 0 ? $this->userRepo->findByTelegramId($targetId) : null;
                if ($user === null) {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                    return;
                }
                $info = $this->translator->get('ad.user_info', $lang, [
                    'id' => (int) $user['telegram_id'],
                    'name' => InputSanitizer::escapeHtml(trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''))),
                    'username' => !empty($user['username']) ? '@' . InputSanitizer::escapeHtml((string) $user['username']) : '-',
                    'lang' => strtoupper((string) ($user['language_code'] ?? 'ar')),
                    'banned' => $this->translator->get(((int) ($user['is_bot_banned'] ?? 0)) === 1 ? 'common.on' : 'common.off', $lang),
                    'admin' => $this->translator->get(((int) ($user['is_global_admin'] ?? 0)) === 1 ? 'common.on' : 'common.off', $lang),
                    'seen' => (string) ($user['last_seen_at'] ?? '-'),
                ]);
                $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'ad:bans');
                $this->adminPanel->render($chatId, null, $info, $kb, $lang);
                return;

            case 'ar_add':
                $scopeGid = (int) ($ctx['scope_gid'] ?? ($groupId ?? 0));
                if ($scopeGid === 0 && !$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $parts = array_map('trim', explode('|', $text));
                if (count($parts) >= 2 && $parts[0] !== '' && $parts[1] !== '') {
                    $matchType = isset($parts[2]) && in_array(strtolower($parts[2]), ['contains', 'exact', 'starts_with', 'regex'], true)
                        ? strtolower($parts[2]) : 'contains';
                    $trLang = isset($parts[3]) && in_array(strtolower($parts[3]), ['ar', 'en', 'es', 'zh', 'ru'], true)
                        ? strtolower($parts[3]) : null;
                    $rid = $this->arRepo->addTrigger($scopeGid === 0 ? null : $scopeGid, $parts[0], $matchType, $trLang, 'reply', $userId);
                    if ($rid !== null) {
                        $this->arRepo->addResponse($rid, $parts[1], $trLang);
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                        $this->v3Panel->showAutoRepliesList($scopeGid, $chatId, null, $lang);
                        return;
                    }
                }
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                $this->v3Panel->showAutoRepliesList($scopeGid, $chatId, null, $lang);
                return;

            case 'ar_add_resp':
                $scopeGid = (int) ($ctx['scope_gid'] ?? ($groupId ?? 0));
                if ($scopeGid === 0 && !$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $replyId = (int) ($ctx['reply_id'] ?? 0);
                $ok = $replyId > 0 && $this->arRepo->addResponse($replyId, $text, null);
                $this->bot->sendMessage($chatId, $this->translator->get($ok ? 'common.saved' : 'common.invalid_input', $lang));
                $this->v3Panel->showAutoReplyDetail($scopeGid, $replyId, $chatId, null, $lang);
                return;

            case 'ar_import':
                $scopeGid = (int) ($ctx['scope_gid'] ?? ($groupId ?? 0));
                if ($scopeGid === 0 && !$this->auth->isSuperAdmin($userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('bot.super_only', $lang));
                    return;
                }
                $imported = $this->arRepo->importJson($scopeGid === 0 ? null : $scopeGid, $text, $userId);
                $this->bot->sendMessage($chatId, $this->translator->get('ar.imported', $lang, ['count' => $imported]));
                $this->v3Panel->showAutoRepliesList($scopeGid, $chatId, null, $lang);
                return;

            case 'pe_add':
                if ($groupId !== null && $this->settingsRepo->addProfanityException($groupId, $text, $userId)) {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                } else {
                    $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                }
                if ($groupId !== null) {
                    $this->v3Panel->showProfanityExceptions($groupId, $chatId, null, $lang);
                }
                return;

            case 'si_pers':
                if ($groupId !== null && $this->socialRepo !== null) {
                    $val = trim($text) === '-' ? null : InputSanitizer::cleanText($text, 480);
                    $this->socialRepo->updateField($groupId, 'personality', $val);
                    $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    $this->v3Panel->showSocialAiHub($groupId, $chatId, null, $lang);
                }
                return;

            case 'si_lim':
                if ($groupId !== null && $this->socialRepo !== null) {
                    $parts = array_map('trim', explode('|', $text));
                    if (count($parts) === 3 && ctype_digit($parts[0]) && ctype_digit($parts[1]) && ctype_digit($parts[2])) {
                        $cdUser = max(0, min(3600, (int) $parts[0]));
                        $cdGroup = max(0, min(3600, (int) $parts[1]));
                        $maxHr = max(1, min(500, (int) $parts[2]));
                        $this->socialRepo->updateField($groupId, 'cooldown_user_sec', $cdUser);
                        $this->socialRepo->updateField($groupId, 'cooldown_group_sec', $cdGroup);
                        $this->socialRepo->updateField($groupId, 'max_per_hour', $maxHr);
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    } else {
                        $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                    }
                    $this->v3Panel->showSocialAiHub($groupId, $chatId, null, $lang);
                }
                return;

            case 'si_exempt':
                if ($groupId !== null && $this->socialRepo !== null) {
                    $targetId = $this->resolveUserId($text);
                    if ($targetId > 0) {
                        $this->socialRepo->toggleExemptUser($groupId, $targetId);
                        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang));
                    } else {
                        $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                    }
                    $this->v3Panel->showSocialAiHub($groupId, $chatId, null, $lang);
                }
                return;
        }

        $kb = Keyboard::make()->back($this->translator->get('common.home', $lang), 'm:home');
        $this->bot->sendMessage($chatId, $this->translator->get('common.saved', $lang), ['reply_markup' => $kb->toArray()]);
    }

    /**
     * Extracts and validates the highest-resolution Telegram photo file_id.
     * Strictly rejects documents, external paths, URLs, and oversized images.
     *
     * @param array<string, mixed> $message
     */
    private function extractValidTelegramPhotoId(array $message): ?string
    {
        if (!isset($message['photo']) || !is_array($message['photo']) || $message['photo'] === []) {
            return null;
        }
        $largest = end($message['photo']);
        if (!is_array($largest)) {
            return null;
        }
        $fileId = $largest['file_id'] ?? null;
        $width = (int) ($largest['width'] ?? 0);
        $height = (int) ($largest['height'] ?? 0);
        $fileSize = (int) ($largest['file_size'] ?? 0);

        if (!is_string($fileId) || trim($fileId) === '' || strlen($fileId) > 255) {
            return null;
        }
        if ($width <= 0 || $height <= 0) {
            return null;
        }
        if ($fileSize > 10485760) {
            return null;
        }
        return trim($fileId);
    }

    /**
     * Resolves and verifies a mandatory subscription channel/group from text, URL, chat ID, or forwarded message.
     * Always responds explicitly with actionable errors or a rich confirmation card.
     *
     * @param array<string, mixed> $message
     */
    private function handleMandatorySubCapture(int $userId, int $chatId, array $message, string $srcType, string $lang): void
    {
        $check = $this->msubMiddleware->resolveAndVerifyFromMessage($message, $srcType);
        if (!$check['ok'] || $check['chat_id'] === null || $check['url'] === '') {
            $errKey = match ($check['reason']) {
                'private_invite_link' => 'ms.err_private_invite',
                'forwarded_from_user' => 'ms.err_fwd_user',
                'invalid_format', 'empty' => 'ms.err_invalid_format',
                default => 'ms.err_unaccessible',
            };
            $msg = $this->translator->get($errKey, $lang);
            if ($errKey === 'ms.err_unaccessible' && $check['api_error'] !== '') {
                $msg .= "\n<code>" . InputSanitizer::escapeHtml($check['api_error']) . '</code>';
            }
            $this->bot->sendMessage($chatId, $msg);
            $this->v3Panel->showMandatorySubHub($userId, $chatId, null, $lang);
            return;
        }

        $resolvedType = $check['chat_type'] === 'channel' ? 'channel' : 'group';
        $isAdmin = $check['is_admin'];
        $saved = $this->msubRepo->upsertSource(
            $resolvedType,
            $check['chat_id'],
            $check['username'],
            $check['title'],
            $check['url'],
            $userId,
            $isAdmin,
            $isAdmin
        );
        $summary = $this->translator->get('ms.summary_card', $lang, [
            'title' => InputSanitizer::escapeHtml($check['title']),
            'username' => $check['username'] !== null ? '@' . InputSanitizer::escapeHtml($check['username']) : '-',
            'chat_id' => (string) $check['chat_id'],
            'type' => $resolvedType,
            'bot_admin' => $this->translator->get($isAdmin ? 'common.on' : 'common.off', $lang),
            'active' => $this->translator->get($isAdmin ? 'common.enabled' : 'common.disabled', $lang),
            'dup' => $this->translator->get($saved['duplicate'] ? 'ms.updated_existing' : 'ms.added_new', $lang),
        ]);
        if (!$isAdmin) {
            $summary .= "\n\n" . $this->translator->get('ms.bot_not_admin', $lang);
        }
        $this->bot->sendMessage($chatId, $summary);
        $this->v3Panel->showMandatorySubHub($userId, $chatId, null, $lang);
    }

    /**
     * Extracts supported welcome/goodbye media from a Telegram message.
     *
     * @param array<string, mixed> $message
     * @return array{type: string, file_id: string}|null
     */
    private function extractWelcomeMedia(array $message): ?array
    {
        if (!empty($message['photo']) && is_array($message['photo'])) {
            $fid = $this->extractValidTelegramPhotoId($message);
            return $fid !== null ? ['type' => 'photo', 'file_id' => $fid] : null;
        }
        foreach (['video', 'animation', 'document', 'sticker'] as $mType) {
            $fid = $message[$mType]['file_id'] ?? null;
            if (is_string($fid) && trim($fid) !== '' && strlen($fid) <= 255) {
                return ['type' => $mType, 'file_id' => trim($fid)];
            }
        }
        return null;
    }

    private function resolveUserId(string $input): int
    {
        $t = trim($input);
        if (ctype_digit($t)) {
            return (int) $t;
        }
        $user = $this->userRepo->findByUsername($t);
        return $user !== null ? (int) $user['telegram_id'] : 0;
    }

    /**
     * Parses a broadcast compose message (text, photo, video, document, or forward) and optional trailing schedule tag.
     *
     * @param array<string, mixed> $message
     * @param array<string, mixed> $ctx
     */
    private function handleBroadcastCompose(int $userId, int $chatId, array $message, array $ctx, string $lang): void
    {
        $scope = (string) ($ctx['scope'] ?? 'all_users');
        $targetIds = isset($ctx['target_ids']) && is_array($ctx['target_ids']) ? array_values(array_map('intval', $ctx['target_ids'])) : null;

        $contentType = 'text';
        $textContent = null;
        $mediaFileId = null;
        $fwdChatId = null;
        $fwdMsgId = null;
        $scheduledAt = null;

        if (!empty($message['forward_from_chat']['id']) && !empty($message['forward_from_message_id'])) {
            $contentType = 'forward';
            $fwdChatId = (int) $message['forward_from_chat']['id'];
            $fwdMsgId = (int) $message['forward_from_message_id'];
        } elseif (!empty($message['photo']) && is_array($message['photo'])) {
            $contentType = 'photo';
            $mediaFileId = $this->extractValidTelegramPhotoId($message);
            $textContent = isset($message['caption']) ? (string) $message['caption'] : '';
        } elseif (!empty($message['video']['file_id'])) {
            $contentType = 'video';
            $mediaFileId = (string) $message['video']['file_id'];
            $textContent = isset($message['caption']) ? (string) $message['caption'] : '';
        } elseif (!empty($message['document']['file_id'])) {
            $contentType = 'document';
            $mediaFileId = (string) $message['document']['file_id'];
            $textContent = isset($message['caption']) ? (string) $message['caption'] : '';
        } else {
            $textContent = trim((string) ($message['text'] ?? ''));
            if ($textContent === '') {
                $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
                $this->v3Panel->showBroadcastHub($userId, $chatId, null, $lang);
                return;
            }
        }

        // Optional trailing schedule syntax: |schedule:YYYY-MM-DD HH:MM (UTC)
        if ($textContent !== null && preg_match('/\s*\|schedule:(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2})\s*$/i', $textContent, $sm)) {
            $dt = str_replace('T', ' ', $sm[1]) . ':00';
            $ts = strtotime($dt . ' UTC');
            if ($ts !== false && $ts > time()) {
                $scheduledAt = gmdate('Y-m-d H:i:s', $ts);
                $textContent = trim(substr($textContent, 0, -strlen($sm[0])));
            }
        }

        if ($contentType === 'photo' && $mediaFileId === null) {
            $this->bot->sendMessage($chatId, $this->translator->get('common.invalid_input', $lang));
            $this->v3Panel->showBroadcastHub($userId, $chatId, null, $lang);
            return;
        }

        $jobId = $this->bcRepo->createJob($userId, $scope, $contentType, $textContent, $mediaFileId, $fwdChatId, $fwdMsgId, $targetIds, $scheduledAt);

        if ($scheduledAt === null) {
            $res = $this->bcService->processJob($jobId, 40);
            $this->bot->sendMessage($chatId, $this->translator->get('bc.done', $lang, [
                'id' => $jobId,
                'sent' => $res['sent'],
                'failed' => $res['failed'],
                'total' => $res['total'],
            ]));
        } else {
            $this->bot->sendMessage($chatId, $this->translator->get('bc.queued', $lang, ['id' => $jobId]));
        }
        $this->v3Panel->showBroadcastDetail($userId, $jobId, $chatId, null, $lang);
    }
}
