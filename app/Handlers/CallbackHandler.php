<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Admin\AdminPanel;
use App\Admin\AiPanel;
use App\Admin\GroupPanel;
use App\Admin\UserManagement;
use App\Admin\V3AdminPanel;
use App\AI\AIManager;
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
use App\Logging\Logger;
use App\Moderation\ModerationService;
use App\Protection\Captcha\CaptchaProtection;
use App\Security\Authorization;
use App\Security\CallbackGuard;
use App\Security\InputSanitizer;
use App\Security\RateLimiter;
use App\Services\BroadcastService;
use App\Services\ConversationService;
use App\Services\MandatorySubMiddleware;
use App\Services\WelcomeService;
use App\Telegram\BotClient;
use App\Telegram\CommandRegistry;
use App\Telegram\Keyboard;

/**
 * Complete inline keyboard router handling every button emitted across the entire bot.
 * Enforces real authorization, callback ownership, rate limiting, and token replay guards.
 */
final class CallbackHandler
{
    public function __construct(
        private readonly BotClient $bot,
        private readonly UserRepository $userRepo,
        private readonly GroupRepository $groupRepo,
        private readonly SettingsRepository $settingsRepo,
        private readonly StartScreenRepository $startScreenRepo,
        private readonly AiRepository $aiRepo,
        private readonly AIManager $aiManager,
        private readonly ModerationService $moderation,
        private readonly CaptchaProtection $captcha,
        private readonly ConversationService $conversation,
        private readonly AdminPanel $adminPanel,
        private readonly GroupPanel $groupPanel,
        private readonly AiPanel $aiPanel,
        private readonly UserManagement $userMgmt,
        private readonly Authorization $auth,
        private readonly CallbackGuard $callbackGuard,
        private readonly RateLimiter $rateLimiter,
        private readonly Translator $translator,
        private readonly CommandRegistry $commandRegistry,
        private readonly Logger $logger,
        private readonly V3AdminPanel $v3Panel,
        private readonly MandatorySubMiddleware $msubMiddleware,
        private readonly MandatorySubRepository $msubRepo,
        private readonly BroadcastRepository $bcRepo,
        private readonly BroadcastService $bcService,
        private readonly AutoReplyRepository $arRepo,
        private readonly DevChannelRepository $dcRepo,
        private readonly ?SocialAiRepository $socialRepo = null,
        private readonly ?WelcomeService $welcomeService = null
    ) {}

    /** @param array<string, mixed> $cb */
    public function handle(array $cb): void
    {
        $cbId = (string) ($cb['id'] ?? '');
        $data = (string) ($cb['data'] ?? '');
        $from = $cb['from'] ?? [];
        $userId = (int) ($from['id'] ?? 0);
        $chatId = (int) ($cb['message']['chat']['id'] ?? 0);
        $msgId = isset($cb['message']['message_id']) ? (int) $cb['message']['message_id'] : null;

        if ($userId <= 0 || $data === '' || $data === 'noop') {
            $this->bot->answerCallbackQuery($cbId);
            return;
        }

        $this->userRepo->upsertFromTelegram($from);
        $lang = $this->translator->normalizeLang($this->userRepo->getLanguage($userId));

        if (!$this->rateLimiter->allow("cb:{$userId}", 60, 60)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.rate_limited', $lang), false);
            return;
        }

        $parts = explode(':', $data);
        $prefix = $parts[0] ?? '';

        // 1. Group CAPTCHA verification buttons (public, locked to target userId)
        if ($prefix === 'cap' && count($parts) >= 4) {
            $this->captcha->handleButtonAnswer($cbId, (int) $parts[1], (int) $parts[2], $userId, $parts[3], $msgId);
            return;
        }

        // Private bot-ban check (super admins are always exempt)
        if ($chatId > 0 && !$this->auth->isSuperAdmin($userId) && $this->userRepo->isBotBanned($userId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', $lang), true);
            return;
        }

        // Mandatory subscription "Verify" button (must remain reachable before enforcement!)
        if ($chatId > 0 && $data === 'ms:verify') {
            $missing = $this->msubMiddleware->getMissingSources($userId);
            if ($missing !== []) {
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('ms.still_missing', $lang), true);
                return;
            }
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('ms.verified', $lang));
            $this->adminPanel->showStartScreen($userId, $chatId, $lang);
            return;
        }

        // Enforce mandatory subscription on private callbacks (except language switcher sl:* and ms:verify)
        if ($chatId > 0 && $prefix !== 'sl' && !$this->msubMiddleware->enforcePrivate($userId, $chatId, $lang, $msgId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('ms.still_missing', $lang));
            return;
        }

        // 2. AI Escalation review buttons (admin-verified)
        if ($prefix === 'esc' && count($parts) >= 4) {
            $gid = (int) $parts[1];
            $escId = (int) $parts[2];
            $act = $parts[3];
            if (!$this->auth->canManageGroup($gid, $userId)) {
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', $lang), true);
                return;
            }
            $esc = $this->aiRepo->getEscalation($escId, $gid);
            if ($esc === null || $esc['status'] !== 'pending') {
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.expired', $lang), true);
                return;
            }
            if ($act === 'ok') {
                $sAct = (string) $esc['suggested_action'];
                $targetUid = (int) $esc['target_user_id'];
                $targetMid = (int) $esc['message_id'];
                $this->moderation->deleteMessage($gid, $targetMid, $userId, 'admin', $targetUid, 'ai_escalation');
                if ($sAct === 'warn') {
                    $this->moderation->warn($gid, $targetUid, '', $userId, 'admin', (string) $esc['category'], $targetMid, $this->groupRepo->getLanguage($gid));
                } elseif ($sAct === 'mute') {
                    $this->moderation->mute($gid, $targetUid, '', $userId, 'admin', (string) $esc['category'], 3600);
                }
                $this->aiRepo->resolveEscalation($escId, $gid, 'approved', $userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.saved', $lang));
            } else {
                $this->aiRepo->resolveEscalation($escId, $gid, 'dismissed', $userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.cancel', $lang));
            }
            if ($msgId !== null) {
                $this->bot->deleteMessage($chatId, $msgId);
            }
            return;
        }

        // 3. Private AI Assistant confirmation buttons
        if ($prefix === 'pa' && count($parts) >= 3) {
            $token = $parts[1];
            $act = $parts[2];
            $consumed = $this->callbackGuard->consumeToken($token, $userId);
            if ($consumed === null) {
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.expired', $lang), true);
                return;
            }
            if ($act === 'no') {
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.cancel', $lang));
                $this->adminPanel->showMainMenu($userId, $chatId, $msgId, $lang);
                return;
            }
            $payload = $consumed['payload'];
            if (str_starts_with($act, 'g')) {
                $pickedGid = (int) substr($act, 1);
                if (!$this->auth->canManageGroup($pickedGid, $userId)) {
                    $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', $lang), true);
                    return;
                }
                $confirmTok = $this->callbackGuard->createToken($userId, 'assistant_apply', $pickedGid, $payload, 600);
                $group = $this->groupRepo->find($pickedGid) ?? [];
                $kb = Keyboard::make()->row([
                    Keyboard::btn($this->translator->get('common.confirm', $lang), "pa:{$confirmTok}:ok"),
                    Keyboard::btn($this->translator->get('common.cancel', $lang), "pa:{$confirmTok}:no"),
                ]);
                $text = $this->translator->get('ga.assistant_confirm', $lang, [
                    'group' => (string) ($group['title'] ?? $pickedGid),
                    'summary' => (string) ($payload['summary'] ?? ''),
                ]);
                $this->bot->answerCallbackQuery($cbId);
                $this->adminPanel->render($chatId, $msgId, $text, $kb, $lang);
                return;
            }
            if ($act === 'ok' && $consumed['chat_id'] !== null) {
                $gid = $consumed['chat_id'];
                if (!$this->auth->canManageGroup($gid, $userId)) {
                    $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', $lang), true);
                    return;
                }
                $group = $this->groupRepo->find($gid) ?? [];
                $kb = Keyboard::make()->back($this->translator->get('common.home', $lang), 'm:home');
                $applied = $this->applyAssistantChange($gid, $payload);
                if (!$applied) {
                    $this->logger->error('AI assistant setting update failed verification', ['chat_id' => $gid, 'user_id' => $userId, 'payload' => $payload]);
                    $this->bot->answerCallbackQuery($cbId, $this->translator->get('ga.assistant_failed', $lang), true);
                    $this->adminPanel->render($chatId, $msgId, $this->translator->get('ga.assistant_failed', $lang), $kb, $lang);
                    return;
                }
                $this->logger->audit($gid, $userId, 'ai_assistant_config', $payload);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.saved', $lang));
                $this->adminPanel->render($chatId, $msgId, $this->translator->get('ga.assistant_applied', $lang, ['group' => (string) ($group['title'] ?? $gid)]), $kb, $lang);
                return;
            }
        }

        // Everything below is STRICTLY private chat administration
        if ($chatId < 0) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', $lang), true);
            return;
        }

        $this->conversation->clear($userId);

        switch ($prefix) {
            case 'm':
                $this->handleMainMenu($parts[1] ?? 'home', (int) ($parts[2] ?? 1), $userId, $chatId, $msgId, $lang);
                break;

            case 'sl':
                $newLang = $this->translator->normalizeLang($parts[1] ?? 'ar');
                $this->userRepo->setLanguage($userId, $newLang);
                $isAuthorized = $this->auth->isSuperAdmin($userId)
                    || $this->groupRepo->countAccessibleGroups($userId, false) > 0;
                $this->commandRegistry->syncForPrivateUser($userId, $newLang, $isAuthorized);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('lang.updated', $newLang));
                $this->adminPanel->showMainMenu($userId, $chatId, $msgId, $newLang);
                return;

            case 'bs':
                if (!$this->auth->isSuperAdmin($userId)) {
                    $this->bot->answerCallbackQuery($cbId, $this->translator->get('bot.super_only', $lang), true);
                    return;
                }
                $key = ($parts[1] ?? '') === 'maint' ? 'maintenance_mode' : 'global_ai_enabled';
                $curr = $this->settingsRepo->getBotSetting($key, '0');
                $this->settingsRepo->setBotSetting($key, $curr === '1' ? '0' : '1', $userId, 'bool');
                $this->adminPanel->showBotSettings($userId, $chatId, $msgId, $lang);
                break;

            case 'ss':
                $this->handleStartScreenRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'g':
                $this->handleGroupRoute((int) ($parts[1] ?? 0), $parts[2] ?? 'hub', $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'gl':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->groupRepo->setLanguage($gid, $this->translator->normalizeLang($parts[2] ?? 'ar'));
                $this->logger->audit($gid, $userId, 'group_language_changed', ['lang' => $parts[2] ?? 'ar']);
                $this->groupPanel->showGroupLanguage($gid, $chatId, $msgId, $lang);
                break;

            case 'p':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->renderProtectionCategory($gid, $parts[2] ?? 'cap', $chatId, $msgId, $lang);
                break;

            case 'pt':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $cat = $parts[2] ?? 'spam';
                $col = $parts[3] ?? '';
                $this->settingsRepo->toggleProtectionField($gid, $col);
                $this->logger->audit($gid, $userId, 'protection_toggled', ['field' => $col]);
                $this->renderProtectionCategory($gid, $cat, $chatId, $msgId, $lang);
                break;

            case 'ps':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $cat = $parts[2] ?? 'spam';
                $col = $parts[3] ?? '';
                $val = $parts[4] ?? '';
                $this->settingsRepo->updateProtectionField($gid, $col, is_numeric($val) ? (int) $val : $val);
                $this->logger->audit($gid, $userId, 'protection_updated', ['field' => $col, 'value' => $val]);
                $this->renderProtectionCategory($gid, $cat, $chatId, $msgId, $lang);
                break;

            case 'gt':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $col = $parts[2] ?? '';
                $gs = $this->settingsRepo->getGroupSettings($gid);
                $next = ((int) ($gs[$col] ?? 0)) === 1 ? 0 : 1;
                $this->settingsRepo->updateGroupField($gid, $col, $next);
                $this->groupPanel->showAdvanced($gid, $chatId, $msgId, $lang);
                break;

            case 'ct':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->settingsRepo->toggleCaptchaField($gid, $parts[2] ?? 'is_enabled');
                $this->groupPanel->showCaptcha($gid, $chatId, $msgId, $lang);
                break;

            case 'cs':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $sub = $parts[2] ?? '';
                $val = $parts[3] ?? '';
                if ($sub === 't') {
                    $this->settingsRepo->updateCaptchaField($gid, 'captcha_type', $val);
                } elseif ($sub === 'o') {
                    $this->settingsRepo->updateCaptchaField($gid, 'timeout_seconds', max(30, min(600, (int) $val)));
                } elseif ($sub === 'f') {
                    $this->settingsRepo->updateCaptchaField($gid, 'fail_action', $val);
                }
                $this->groupPanel->showCaptcha($gid, $chatId, $msgId, $lang);
                break;

            case 'ci':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $sub = $parts[2] ?? 'cq';
                $this->conversation->set($userId, "cap_{$sub}", $gid);
                $promptKey = match ($sub) {
                    'cm' => 'welcome.prompt_msg',
                    'cb' => 'common.send_text_prompt',
                    default => 'cap.prompt_custom_q',
                };
                $this->promptInput($chatId, $msgId, $this->translator->get($promptKey, $lang), "p:{$gid}:cap", $lang);
                break;

            case 'dm':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->groupPanel->showDomains($gid, ($parts[2] ?? 'allow') === 'block' ? 'block' : 'allow', $chatId, $msgId, $lang);
                break;

            case 'da':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $type = ($parts[2] ?? 'allow') === 'block' ? 'block' : 'allow';
                $this->conversation->set($userId, 'add_domain', $gid, ['type' => $type]);
                $this->promptInput($chatId, $msgId, $this->translator->get('links.domain_prompt', $lang), "dm:{$gid}:{$type}", $lang);
                break;

            case 'dd':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $type = ($parts[2] ?? 'allow') === 'block' ? 'block' : 'allow';
                $this->settingsRepo->removeDomain($gid, $type, (int) ($parts[3] ?? 0));
                $this->groupPanel->showDomains($gid, $type, $chatId, $msgId, $lang);
                break;

            case 'wl':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->groupPanel->showBannedWords($gid, $chatId, $msgId, $lang, max(1, (int) ($parts[2] ?? 1)));
                break;

            case 'wa':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->conversation->set($userId, 'add_banned_word', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get('prof.word_prompt', $lang), "wl:{$gid}:1", $lang);
                break;

            case 'wd':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->settingsRepo->removeBannedWord($gid, (int) ($parts[2] ?? 0));
                $this->groupPanel->showBannedWords($gid, $chatId, $msgId, $lang, 1);
                break;

            case 'wt':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $sub = $parts[2] ?? 'wel';
                if ($sub === 'wel') {
                    $w = $this->settingsRepo->getWelcome($gid);
                    $this->settingsRepo->updateWelcome($gid, ['is_enabled' => ((int) ($w['is_enabled'] ?? 1)) === 1 ? 0 : 1]);
                } elseif ($sub === 'gb') {
                    $gb = $this->settingsRepo->getGoodbye($gid);
                    $this->settingsRepo->updateGoodbye($gid, ['is_enabled' => ((int) ($gb['is_enabled'] ?? 0)) === 1 ? 0 : 1]);
                } elseif ($sub === 'del') {
                    $w = $this->settingsRepo->getWelcome($gid);
                    $this->settingsRepo->updateWelcome($gid, ['delete_previous' => ((int) ($w['delete_previous'] ?? 1)) === 1 ? 0 : 1]);
                } elseif ($sub === 'cap') {
                    $w = $this->settingsRepo->getWelcome($gid);
                    $this->settingsRepo->updateWelcome($gid, ['integrate_captcha' => ((int) ($w['integrate_captcha'] ?? 1)) === 1 ? 0 : 1]);
                } elseif ($sub === 'rmed') {
                    $this->settingsRepo->updateWelcome($gid, ['media_type' => 'none', 'media_file_id' => null]);
                } elseif ($sub === 'cvar') {
                    $this->settingsRepo->updateWelcome($gid, ['variations_json' => null]);
                    $this->settingsRepo->updateGoodbye($gid, ['variations_json' => null]);
                } elseif ($sub === 'pwel') {
                    $this->welcomeService?->previewToPrivate($gid, $chatId, 'welcome', $from);
                } elseif ($sub === 'pgb') {
                    $this->welcomeService?->previewToPrivate($gid, $chatId, 'goodbye', $from);
                }
                $this->groupPanel->showWelcome($gid, $chatId, $msgId, $lang);
                break;

            case 'wi':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $sub = $parts[2] ?? 'wel';
                $stateMap = [
                    'wel' => 'wel_msg',
                    'gb' => 'gb_msg',
                    'btn' => 'wel_btn',
                    'wvar' => 'wel_var',
                    'gvar' => 'gb_var',
                    'wmed' => 'wel_media',
                ];
                $this->conversation->set($userId, $stateMap[$sub] ?? 'wel_msg', $gid);
                $promptKey = match ($sub) {
                    'btn' => 'welcome.prompt_btn',
                    'wvar', 'gvar' => 'welcome.prompt_var',
                    'wmed' => 'welcome.prompt_media',
                    default => 'welcome.prompt_msg',
                };
                $this->promptInput($chatId, $msgId, $this->translator->get($promptKey, $lang), "g:{$gid}:wel", $lang);
                break;

            case 'ra':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->conversation->set($userId, 'add_custom_rule', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get('rules.prompt', $lang), "g:{$gid}:rul", $lang);
                break;

            case 'rd':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->settingsRepo->removeCustomRule($gid, (int) ($parts[2] ?? 0));
                $this->groupPanel->showRules($gid, $chatId, $msgId, $lang);
                break;

            case 'ai':
                $this->handleAiPersonalRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'ga':
                $this->handleGroupAiRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'ul':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $this->userMgmt->showList($gid, $parts[2] ?? 'adm', $chatId, $msgId, $lang);
                break;

            case 'ui':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $sub = $parts[2] ?? 'look';
                $map = ['look' => 'user_lookup', 'amod' => 'user_add_mod', 'atru' => 'user_add_trusted'];
                $this->conversation->set($userId, $map[$sub] ?? 'user_lookup', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get('users.lookup_prompt', $lang), "g:{$gid}:usr", $lang);
                break;

            case 'ur':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $role = $parts[2] ?? 'mod';
                $targetUid = (int) ($parts[3] ?? 0);
                if ($role === 'mod') {
                    $this->groupRepo->removeModerator($gid, $targetUid);
                } else {
                    $this->groupRepo->removeExemption($gid, $targetUid);
                }
                $this->userMgmt->showList($gid, $role, $chatId, $msgId, $lang);
                break;

            case 'ua':
                $gid = (int) ($parts[1] ?? 0);
                if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
                    return;
                }
                $targetUid = (int) ($parts[2] ?? 0);
                $act = $parts[3] ?? '';
                $this->executeUserPanelAction($gid, $targetUid, $act, $userId, $cbId, $lang);
                $this->userMgmt->showUserProfile($gid, $targetUid, $chatId, $msgId, $lang);
                return;

            case 'ms':
                $this->handleMandatorySubRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'bc':
                $this->handleBroadcastRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'dc':
                $this->handleDevChannelRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'ad':
                $this->handleAdminV3Route($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'ar':
                $this->handleAutoReplyRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'pe':
                $this->handleProfanityExcRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;

            case 'si':
                $this->handleSocialAiRoute($parts, $userId, $chatId, $msgId, $cbId, $lang);
                return;
        }

        $this->bot->answerCallbackQuery($cbId);
    }

    private function handleMainMenu(string $section, int $page, int $userId, int $chatId, ?int $msgId, string $lang): void
    {
        $isSuper = $this->auth->isSuperAdmin($userId);
        if (in_array($section, ['bot', 'stats'], true) && !$isSuper) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->adminPanel->render($chatId, $msgId, $this->translator->get('bot.super_only', $lang), $kb, $lang);
            return;
        }
        if (in_array($section, ['groups', 'prot', 'users'], true) && !$isSuper && $this->groupRepo->countAccessibleGroups($userId, false) === 0) {
            $kb = Keyboard::make()->back($this->translator->get('common.back', $lang), 'm:home');
            $this->adminPanel->render($chatId, $msgId, $this->translator->get('common.unauthorized', $lang), $kb, $lang);
            return;
        }

        match ($section) {
            'groups' => $this->groupPanel->showGroupsList($userId, $chatId, $msgId, $lang, $page, 'hub'),
            'prot' => $this->groupPanel->showGroupsList($userId, $chatId, $msgId, $lang, $page, 'prot'),
            'users' => $this->groupPanel->showGroupsList($userId, $chatId, $msgId, $lang, $page, 'users'),
            'ai' => $this->aiPanel->showAiHome($userId, $chatId, $msgId, $lang),
            'stats' => $this->adminPanel->showGlobalStats($userId, $chatId, $msgId, $lang),
            'lang' => $this->adminPanel->showLanguages($chatId, $msgId, $lang),
            'bot' => $this->adminPanel->showBotSettings($userId, $chatId, $msgId, $lang),
            'help' => $this->adminPanel->showHelp($chatId, $msgId, $lang),
            default => $this->adminPanel->showMainMenu($userId, $chatId, $msgId, $lang),
        };
    }

    private function handleGroupRoute(int $gid, string $action, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
            return;
        }
        switch ($action) {
            case 'prot':
                $this->groupPanel->showProtectionHub($gid, $chatId, $msgId, $lang);
                break;
            case 'ai':
                $this->aiPanel->showGroupAi($gid, $chatId, $msgId, $lang);
                break;
            case 'usr':
                $this->userMgmt->showHub($gid, $chatId, $msgId, $lang);
                break;
            case 'wel':
                $this->groupPanel->showWelcome($gid, $chatId, $msgId, $lang);
                break;
            case 'rul':
                $this->groupPanel->showRules($gid, $chatId, $msgId, $lang);
                break;
            case 'lang':
                $this->groupPanel->showGroupLanguage($gid, $chatId, $msgId, $lang);
                break;
            case 'st':
                $this->groupPanel->showGroupStats($gid, $chatId, $msgId, $lang);
                break;
            case 'log':
                $this->conversation->set($userId, 'set_log_channel', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get('groups.log_prompt', $lang), "g:{$gid}:hub", $lang);
                break;
            case 'lck':
                $group = $this->groupRepo->find($gid) ?? [];
                $next = ((int) ($group['emergency_lockdown'] ?? 0)) !== 1;
                $this->groupRepo->setLockdown($gid, $next, $next ? gmdate('Y-m-d H:i:s', time() + 1800) : null);
                $this->logger->audit($gid, $userId, 'lockdown_toggled', ['active' => $next]);
                $this->groupPanel->showGroupHub($gid, $chatId, $msgId, $lang);
                break;
            case 'syn':
                $res = $this->bot->getChatAdministrators($gid);
                if (($res['ok'] ?? false) === true && is_array($res['result'] ?? null)) {
                    $this->groupRepo->syncAdmins($gid, $res['result']);
                }
                $cnt = $this->bot->getChatMemberCount($gid);
                if (($cnt['ok'] ?? false) === true && is_numeric($cnt['result'] ?? null)) {
                    $this->groupRepo->updateMemberCount($gid, (int) $cnt['result']);
                }
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('groups.synced', $lang));
                $this->groupPanel->showGroupHub($gid, $chatId, $msgId, $lang);
                return;
            default:
                $this->groupPanel->showGroupHub($gid, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleAiPersonalRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        $sub = $parts[1] ?? 'keys';
        switch ($sub) {
            case 'keys':
                $this->aiPanel->showUserKeys($userId, $chatId, $msgId, $lang);
                break;
            case 'add':
                $this->aiPanel->showProviderPicker($chatId, $msgId, $lang);
                break;
            case 'ap':
                $prov = strtolower($parts[2] ?? 'gemini');
                $this->conversation->set($userId, 'add_api_key', null, ['provider' => $prov]);
                $this->promptInput($chatId, $msgId, $this->translator->get('ai.prompt_key', $lang, ['provider' => strtoupper($prov)]), 'ai:keys:1', $lang);
                break;
            case 'grp':
                $this->groupPanel->showGroupsList($userId, $chatId, $msgId, $lang, max(1, (int) ($parts[2] ?? 1)), 'ai');
                break;
            case 'k':
                $this->aiPanel->showKeyDetail((int) ($parts[2] ?? 0), $userId, $chatId, $msgId, $lang);
                break;
            case 'kt':
                $kid = (int) ($parts[2] ?? 0);
                $ok = $this->aiManager->testUserKey($kid, $userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get($ok ? 'ai.test_valid' : 'ai.test_invalid', $lang), true);
                $this->aiPanel->showKeyDetail($kid, $userId, $chatId, $msgId, $lang);
                return;
            case 'km':
                $this->aiPanel->showModelPicker((int) ($parts[2] ?? 0), $userId, $chatId, $msgId, $lang);
                break;
            case 'kms':
                $kid = (int) ($parts[2] ?? 0);
                $idx = (int) ($parts[3] ?? 0);
                $models = $this->aiManager->listModelsForKey($kid, $userId);
                if (isset($models[$idx])) {
                    $this->aiRepo->setKeyModel($kid, $userId, $models[$idx]);
                    $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.saved', $lang));
                }
                $this->aiPanel->showKeyDetail($kid, $userId, $chatId, $msgId, $lang);
                return;
            case 'ktg':
                $kid = (int) ($parts[2] ?? 0);
                $this->aiRepo->toggleKeyEnabled($kid, $userId);
                $this->aiPanel->showKeyDetail($kid, $userId, $chatId, $msgId, $lang);
                break;
            case 'kdf':
                $kid = (int) ($parts[2] ?? 0);
                $this->aiRepo->setDefaultKey($kid, $userId);
                $this->aiPanel->showKeyDetail($kid, $userId, $chatId, $msgId, $lang);
                break;
            case 'kfb':
                $kid = (int) ($parts[2] ?? 0);
                $this->aiRepo->toggleFallbackKey($kid, $userId);
                $this->aiPanel->showKeyDetail($kid, $userId, $chatId, $msgId, $lang);
                break;
            case 'kd':
                $this->aiPanel->showKeyDeleteConfirm((int) ($parts[2] ?? 0), $userId, $chatId, $msgId, $lang);
                break;
            case 'kdc':
                $kid = (int) ($parts[2] ?? 0);
                $this->aiRepo->deleteKey($kid, $userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.deleted', $lang));
                $this->aiPanel->showUserKeys($userId, $chatId, $msgId, $lang);
                return;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleGroupAiRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        $gid = (int) ($parts[1] ?? 0);
        if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
            return;
        }
        $sub = $parts[2] ?? '';
        switch ($sub) {
            case 'tgl':
                $this->aiRepo->toggleGroupField($gid, 'is_enabled');
                $this->aiPanel->showGroupAi($gid, $chatId, $msgId, $lang);
                break;
            case 'own':
                $keys = $this->aiRepo->listUserKeys($userId);
                if ($keys === []) {
                    $this->bot->answerCallbackQuery($cbId, $this->translator->get('ai.keys_empty', $lang), true);
                    return;
                }
                $first = $keys[0];
                $this->aiRepo->assignGroupAi($gid, $userId, (string) $first['provider_slug'], (int) $first['id'], $first['preferred_model'] !== null ? (string) $first['preferred_model'] : null, $userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.saved', $lang));
                $this->aiPanel->showGroupAi($gid, $chatId, $msgId, $lang);
                return;
            case 'mdm':
                $this->aiPanel->showGroupAiModes($gid, $chatId, $msgId, $lang);
                break;
            case 'm':
                $mode = $parts[3] ?? 'admin_requested';
                if (in_array($mode, ['autonomous', 'admin_requested', 'selected_moderators', 'hybrid'], true)) {
                    $this->aiRepo->updateGroupField($gid, 'mode', $mode);
                }
                $this->aiPanel->showGroupAi($gid, $chatId, $msgId, $lang);
                break;
            case 'stm':
                $this->aiPanel->showGroupAiStrictness($gid, $chatId, $msgId, $lang);
                break;
            case 's':
                $st = $parts[3] ?? 'balanced';
                if (in_array($st, ['lenient', 'balanced', 'strict'], true)) {
                    $this->aiRepo->updateGroupField($gid, 'strictness', $st);
                }
                $this->aiPanel->showGroupAi($gid, $chatId, $msgId, $lang);
                break;
            case 'prm':
                $this->aiPanel->showGroupAiProviders($gid, $chatId, $msgId, $lang);
                break;
            case 'p':
                $prov = $parts[3] ?? 'gemini';
                $assign = $this->aiRepo->getGroupAssignment($gid);
                $ownerId = $assign !== null ? (int) $assign['authorized_key_owner_id'] : $userId;
                $this->aiRepo->assignGroupAi($gid, $ownerId, $prov, null, null, $userId);
                $this->aiPanel->showGroupAi($gid, $chatId, $msgId, $lang);
                break;
            case 'ctm':
                $this->aiPanel->showGroupAiCategories($gid, $chatId, $msgId, $lang);
                break;
            case 'c':
                $cat = $parts[3] ?? '';
                if (in_array($cat, ['insults', 'spam', 'scam', 'hate', 'nsfw', 'offtopic'], true)) {
                    $this->aiRepo->toggleGroupField($gid, "mod_{$cat}");
                }
                $this->aiPanel->showGroupAiCategories($gid, $chatId, $msgId, $lang);
                break;
            case 'pem':
                $this->aiPanel->showGroupAiPersonality($gid, $chatId, $msgId, $lang);
                break;
            case 'mds':
                $this->aiPanel->showGroupAiModerators($gid, $chatId, $msgId, $lang);
                break;
            case 'rm':
                $this->aiRepo->revokeAiPermission($gid, (int) ($parts[3] ?? 0));
                $this->aiPanel->showGroupAiModerators($gid, $chatId, $msgId, $lang);
                break;
            case 'e':
                $field = $parts[3] ?? 'pers';
                $stateMap = ['pers' => 'ga_pers', 'rules' => 'ga_rules', 'top' => 'ga_top', 'proh' => 'ga_proh', 'amod' => 'ga_amod'];
                $promptMap = ['pers' => 'ga.prompt_personality', 'rules' => 'ga.prompt_rules', 'top' => 'ga.prompt_topics', 'proh' => 'ga.prompt_prohibited', 'amod' => 'ga.prompt_mod_id'];
                $this->conversation->set($userId, $stateMap[$field] ?? 'ga_pers', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get($promptMap[$field] ?? 'ga.prompt_personality', $lang), "g:{$gid}:ai", $lang);
                break;
            default:
                $this->aiPanel->showGroupAi($gid, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    private function renderProtectionCategory(int $gid, string $cat, int $chatId, ?int $msgId, string $lang): void
    {
        match ($cat) {
            'cap' => $this->groupPanel->showCaptcha($gid, $chatId, $msgId, $lang),
            'spam' => $this->groupPanel->showAntiSpam($gid, $chatId, $msgId, $lang),
            'fld' => $this->groupPanel->showAntiFlood($gid, $chatId, $msgId, $lang),
            'raid' => $this->groupPanel->showAntiRaid($gid, $chatId, $msgId, $lang),
            'lnk' => $this->groupPanel->showLinks($gid, $chatId, $msgId, $lang),
            'med' => $this->groupPanel->showMedia($gid, $chatId, $msgId, $lang),
            'prf' => $this->groupPanel->showProfanity($gid, $chatId, $msgId, $lang),
            'acc' => $this->groupPanel->showAccount($gid, $chatId, $msgId, $lang),
            'prm' => $this->groupPanel->showPermissions($gid, $chatId, $msgId, $lang),
            'adv' => $this->groupPanel->showAdvanced($gid, $chatId, $msgId, $lang),
            default => $this->groupPanel->showProtectionHub($gid, $chatId, $msgId, $lang),
        };
    }

    private function executeUserPanelAction(int $gid, int $targetUid, string $action, int $actorId, string $cbId, string $lang): void
    {
        $ok = match ($action) {
            'warn' => $this->moderation->warn($gid, $targetUid, '', $actorId, 'admin', 'admin_panel', null, $this->groupRepo->getLanguage($gid))['ok'],
            'unwarn' => $this->moderation->unwarn($gid, $targetUid, $actorId),
            'mute1h' => $this->moderation->mute($gid, $targetUid, '', $actorId, 'admin', 'admin_panel', 3600, time()),
            'unmute' => $this->moderation->unmute($gid, $targetUid, '', $actorId, 'admin'),
            'kick' => $this->moderation->kick($gid, $targetUid, '', $actorId, 'admin', 'admin_panel'),
            'ban' => $this->moderation->ban($gid, $targetUid, '', $actorId, 'admin', 'admin_panel', 0),
            'unban' => $this->moderation->unban($gid, $targetUid, '', $actorId, 'admin'),
            default => false,
        };
        $this->bot->answerCallbackQuery($cbId, $this->translator->get($ok ? 'common.saved' : 'mod.action_failed', $lang));
    }

    /**
     * Applies an AI-assistant configuration change, couples required parent enable flags,
     * and RE-READS the database to verify persistence BEFORE reporting success.
     *
     * @param array<string, mixed> $payload
     */
    private function applyAssistantChange(int $gid, array $payload): bool
    {
        $target = (string) ($payload['target'] ?? '');
        $field = (string) ($payload['field'] ?? '');
        $value = ((int) ($payload['value'] ?? 1)) === 1 ? 1 : 0;

        if ($field === '' || !in_array($target, ['protection', 'captcha', 'welcome', 'goodbye', 'ai'], true)) {
            return false;
        }

        switch ($target) {
            case 'protection':
                if (!$this->settingsRepo->updateProtectionField($gid, $field, $value)) {
                    return false;
                }
                // Couple parent master toggle when enabling a specific sub-block
                $parentField = null;
                if ($value === 1) {
                    if (str_starts_with($field, 'media_block_')) {
                        $parentField = 'media_enabled';
                    } elseif (str_starts_with($field, 'links_block_')) {
                        $parentField = 'links_enabled';
                    } elseif (str_starts_with($field, 'forward_block_')) {
                        $parentField = 'forward_enabled';
                    }
                }
                if ($parentField !== null) {
                    $this->settingsRepo->updateProtectionField($gid, $parentField, 1);
                }
                $row = $this->settingsRepo->getProtection($gid);
                $verified = array_key_exists($field, $row) && (int) $row[$field] === $value;
                if ($parentField !== null) {
                    $verified = $verified && (int) ($row[$parentField] ?? 0) === 1;
                }
                return $verified;

            case 'captcha':
                if (!$this->settingsRepo->updateCaptchaField($gid, $field, $value)) {
                    return false;
                }
                $row = $this->settingsRepo->getCaptcha($gid);
                return array_key_exists($field, $row) && (int) $row[$field] === $value;

            case 'welcome':
                $this->settingsRepo->updateWelcome($gid, [$field => $value]);
                $row = $this->settingsRepo->getWelcome($gid);
                return array_key_exists($field, $row) && (int) $row[$field] === $value;

            case 'goodbye':
                $this->settingsRepo->updateGoodbye($gid, [$field => $value]);
                $row = $this->settingsRepo->getGoodbye($gid);
                return array_key_exists($field, $row) && (int) $row[$field] === $value;

            case 'ai':
                if (!$this->aiRepo->updateGroupField($gid, $field, $value)) {
                    return false;
                }
                $row = $this->aiRepo->getGroupSettings($gid);
                return array_key_exists($field, $row) && (int) $row[$field] === $value;
        }

        return false;
    }

    private function requireManage(string $cbId, int $gid, int $userId, string $lang): bool
    {
        if ($gid >= 0 || !$this->auth->canManageGroup($gid, $userId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.unauthorized', $lang), true);
            return false;
        }
        return true;
    }

    /**
     * Super-admin-only Start Screen & Welcome Image routes (prefix: ss:).
     * @param list<string> $parts
     */
    private function handleStartScreenRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('bot.super_only', $lang), true);
            return;
        }

        $sub = $parts[1] ?? 'hub';
        switch ($sub) {
            case 'hub':
                $this->adminPanel->showStartScreenHub($userId, $chatId, $msgId, $lang);
                break;
            case 'img':
                $this->adminPanel->showWelcomeImageMenu($userId, $chatId, $msgId, $lang);
                break;
            case 'iv':
                $this->adminPanel->viewCurrentWelcomeImage($userId, $chatId, $lang);
                break;
            case 'iu':
            case 'ir':
                $this->conversation->set($userId, 'ss_upload_img', null);
                $this->promptInput($chatId, $msgId, $this->translator->get('ss.prompt_photo', $lang), 'ss:img', $lang);
                break;
            case 'id':
                $this->startScreenRepo->setCurrentImage(null, $userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('ss.image_removed', $lang), true);
                $this->adminPanel->showWelcomeImageMenu($userId, $chatId, $msgId, $lang);
                return;
            case 'irst':
                $ok = $this->startScreenRepo->restoreDefaultImage($userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get($ok ? 'ss.image_restored' : 'ss.no_default_image', $lang), true);
                $this->adminPanel->showWelcomeImageMenu($userId, $chatId, $msgId, $lang);
                return;
            case 'itgl':
                $curr = $this->startScreenRepo->isImageEnabled();
                $this->startScreenRepo->setImageEnabled(!$curr, $userId);
                $this->adminPanel->showWelcomeImageMenu($userId, $chatId, $msgId, $lang);
                break;
            case 'tl':
                $this->adminPanel->showStartLocalePicker($userId, $chatId, $msgId, 'title', $lang);
                break;
            case 'dl':
                $this->adminPanel->showStartLocalePicker($userId, $chatId, $msgId, 'desc', $lang);
                break;
            case 'et':
                $targetLang = $this->translator->normalizeLang($parts[2] ?? 'ar');
                $this->conversation->set($userId, 'ss_title', null, ['lang' => $targetLang]);
                $prompt = $this->translator->get('ss.prompt_title', $lang, ['lang' => Translator::LABELS[$targetLang] ?? strtoupper($targetLang)]);
                $this->promptInput($chatId, $msgId, $prompt, 'ss:hub', $lang);
                break;
            case 'ed':
                $targetLang = $this->translator->normalizeLang($parts[2] ?? 'ar');
                $this->conversation->set($userId, 'ss_desc', null, ['lang' => $targetLang]);
                $prompt = $this->translator->get('ss.prompt_desc', $lang, ['lang' => Translator::LABELS[$targetLang] ?? strtoupper($targetLang)]);
                $this->promptInput($chatId, $msgId, $prompt, 'ss:hub', $lang);
                break;
            case 'btns':
                $this->adminPanel->showStartButtonsList($userId, $chatId, $msgId, $lang);
                break;
            case 'bau':
                $this->conversation->set($userId, 'ss_add_url_btn', null);
                $this->promptInput($chatId, $msgId, $this->translator->get('ss.prompt_new_url_btn', $lang), 'ss:btns', $lang);
                break;
            case 'bd':
                $this->adminPanel->showStartButtonDetail($userId, (int) ($parts[2] ?? 0), $chatId, $msgId, $lang);
                break;
            case 'bt':
                $btnId = (int) ($parts[2] ?? 0);
                $this->startScreenRepo->toggleButton($btnId, $userId);
                $this->adminPanel->showStartButtonDetail($userId, $btnId, $chatId, $msgId, $lang);
                break;
            case 'bdel':
                $this->startScreenRepo->deleteCustomButton((int) ($parts[2] ?? 0));
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.deleted', $lang));
                $this->adminPanel->showStartButtonsList($userId, $chatId, $msgId, $lang);
                return;
            case 'bl':
                $this->adminPanel->showStartLocalePicker($userId, $chatId, $msgId, 'btn', $lang, (int) ($parts[2] ?? 0));
                break;
            case 'ebl':
                $btnId = (int) ($parts[2] ?? 0);
                $targetLang = $this->translator->normalizeLang($parts[3] ?? 'ar');
                $this->conversation->set($userId, 'ss_btn_label', null, ['btn_id' => $btnId, 'lang' => $targetLang]);
                $prompt = $this->translator->get('ss.prompt_btn_label', $lang, ['lang' => Translator::LABELS[$targetLang] ?? strtoupper($targetLang)]);
                $this->promptInput($chatId, $msgId, $prompt, "ss:bd:{$btnId}", $lang);
                break;
            case 'ebu':
                $btnId = (int) ($parts[2] ?? 0);
                $this->conversation->set($userId, 'ss_btn_url', null, ['btn_id' => $btnId]);
                $this->promptInput($chatId, $msgId, $this->translator->get('ss.prompt_btn_url', $lang), "ss:bd:{$btnId}", $lang);
                break;
            case 'rst':
                $this->adminPanel->showStartRestoreConfirm($userId, $chatId, $msgId, $lang);
                break;
            case 'rstc':
                $this->startScreenRepo->restoreDefaults($userId);
                $this->logger->audit(null, $userId, 'start_screen_restored', []);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('ss.screen_restored', $lang), true);
                $this->adminPanel->showStartScreenHub($userId, $chatId, $msgId, $lang);
                return;
            default:
                $this->adminPanel->showStartScreenHub($userId, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    private function promptInput(int $chatId, ?int $msgId, string $prompt, string $backData, string $lang): void
    {
        $kb = Keyboard::make()->back($this->translator->get('common.cancel', $lang), $backData);
        $this->adminPanel->render($chatId, $msgId, $prompt, $kb, $lang);
    }

    /** @param list<string> $parts */
    private function handleMandatorySubRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('bot.super_only', $lang), true);
            return;
        }
        $sub = $parts[1] ?? 'hub';
        switch ($sub) {
            case 'tgl':
                $curr = $this->settingsRepo->getBotSetting('mandatory_sub_enabled', '0');
                $this->settingsRepo->setBotSetting('mandatory_sub_enabled', $curr === '1' ? '0' : '1', $userId, 'bool');
                $this->v3Panel->showMandatorySubHub($userId, $chatId, $msgId, $lang);
                break;
            case 'add':
                $kind = $parts[2] ?? 'ch';
                if ($kind === 'wb') {
                    $this->conversation->set($userId, 'ms_add_wb', null);
                    $this->promptInput($chatId, $msgId, $this->translator->get('ms.prompt_website', $lang), 'ms:hub', $lang);
                } elseif ($kind === 'gr') {
                    $this->conversation->set($userId, 'ms_add_gr', null);
                    $this->promptInput($chatId, $msgId, $this->translator->get('ms.prompt_group', $lang), 'ms:hub', $lang);
                } else {
                    $this->conversation->set($userId, 'ms_add_ch', null);
                    $this->promptInput($chatId, $msgId, $this->translator->get('ms.prompt_channel', $lang), 'ms:hub', $lang);
                }
                break;
            case 'msg':
                $this->conversation->set($userId, 'ms_msg', null);
                $this->promptInput($chatId, $msgId, $this->translator->get('ms.prompt_msg', $lang), 'ms:hub', $lang);
                break;
            case 'd':
                $this->v3Panel->showMandatorySubDetail($userId, (int) ($parts[2] ?? 0), $chatId, $msgId, $lang);
                break;
            case 'r':
                $this->msubRepo->remove((int) ($parts[2] ?? 0));
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.deleted', $lang));
                $this->v3Panel->showMandatorySubHub($userId, $chatId, $msgId, $lang);
                return;
            case 'chk':
                $id = (int) ($parts[2] ?? 0);
                $src = $this->msubRepo->find($id);
                if ($src !== null && ($src['source_type'] ?? '') !== 'website') {
                    $target = !empty($src['chat_id']) ? (int) $src['chat_id'] : (!empty($src['username']) ? '@' . $src['username'] : '');
                    $res = $this->msubMiddleware->verifyBotIsAdmin($target);
                    $this->msubRepo->updateBotAdminStatus($id, $res['is_admin']);
                    $alert = $this->translator->get($res['is_admin'] ? 'ms.admin_ok' : 'ms.bot_not_admin', $lang);
                    if (!$res['is_admin'] && $res['api_error'] !== '') {
                        $alert = mb_substr($alert . ' (' . $res['api_error'] . ')', 0, 195, 'UTF-8');
                    }
                    $this->bot->answerCallbackQuery($cbId, $alert, true);
                    $this->v3Panel->showMandatorySubDetail($userId, $id, $chatId, $msgId, $lang);
                    return;
                }
                $this->v3Panel->showMandatorySubDetail($userId, $id, $chatId, $msgId, $lang);
                break;
            case 't':
                $id = (int) ($parts[2] ?? 0);
                $src = $this->msubRepo->find($id);
                if ($src !== null) {
                    $wantActive = ((int) ($src['is_active'] ?? 0)) !== 1;
                    if ($wantActive && ($src['source_type'] ?? '') !== 'website') {
                        $target = !empty($src['chat_id']) ? (int) $src['chat_id'] : (!empty($src['username']) ? '@' . $src['username'] : '');
                        $res = $this->msubMiddleware->verifyBotIsAdmin($target);
                        if (!$res['is_admin']) {
                            $this->msubRepo->setActive($id, false, false);
                            $alert = $this->translator->get('ms.bot_not_admin', $lang);
                            if ($res['api_error'] !== '') {
                                $alert = mb_substr($alert . ' (' . $res['api_error'] . ')', 0, 195, 'UTF-8');
                            }
                            $this->bot->answerCallbackQuery($cbId, $alert, true);
                            $this->v3Panel->showMandatorySubDetail($userId, $id, $chatId, $msgId, $lang);
                            return;
                        }
                        $this->msubRepo->setActive($id, true, true);
                    } else {
                        $this->msubRepo->setActive($id, $wantActive);
                    }
                }
                $this->v3Panel->showMandatorySubDetail($userId, $id, $chatId, $msgId, $lang);
                break;
            default:
                $this->v3Panel->showMandatorySubHub($userId, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleBroadcastRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('bot.super_only', $lang), true);
            return;
        }
        $sub = $parts[1] ?? 'hub';
        switch ($sub) {
            case 'new':
                $scope = $parts[2] ?? 'all_users';
                if (!in_array($scope, ['all_users', 'groups', 'selected_users', 'all'], true)) {
                    $scope = 'all_users';
                }
                if ($scope === 'selected_users') {
                    $this->conversation->set($userId, 'bc_selected_ids', null, ['scope' => $scope]);
                    $this->promptInput($chatId, $msgId, $this->translator->get('bc.prompt_targets', $lang), 'bc:hub', $lang);
                } else {
                    $this->conversation->set($userId, 'bc_compose', null, ['scope' => $scope]);
                    $this->promptInput($chatId, $msgId, $this->translator->get('bc.prompt_content', $lang), 'bc:hub', $lang);
                }
                break;
            case 'j':
                $this->v3Panel->showBroadcastDetail($userId, (int) ($parts[2] ?? 0), $chatId, $msgId, $lang);
                break;
            case 'c':
                $jobId = (int) ($parts[2] ?? 0);
                $this->bcRepo->cancel($jobId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('bc.cancelled', $lang));
                $this->v3Panel->showBroadcastDetail($userId, $jobId, $chatId, $msgId, $lang);
                return;
            case 'run':
                $jobId = (int) ($parts[2] ?? 0);
                $res = $this->bcService->processJob($jobId, 40);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('bc.done', $lang, [
                    'id' => $jobId, 'sent' => $res['sent'], 'failed' => $res['failed'], 'total' => $res['total'],
                ]), true);
                $this->v3Panel->showBroadcastDetail($userId, $jobId, $chatId, $msgId, $lang);
                return;
            default:
                $this->v3Panel->showBroadcastHub($userId, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleDevChannelRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('bot.super_only', $lang), true);
            return;
        }
        $sub = $parts[1] ?? 'hub';
        switch ($sub) {
            case 'tgl':
                $this->dcRepo->toggleFlag('is_enabled', $userId);
                $this->v3Panel->showDevChannelHub($userId, $chatId, $msgId, $lang);
                break;
            case 'st':
                $this->dcRepo->toggleFlag('show_on_start', $userId);
                $this->v3Panel->showDevChannelHub($userId, $chatId, $msgId, $lang);
                break;
            case 'hlp':
                $this->dcRepo->toggleFlag('show_on_help', $userId);
                $this->v3Panel->showDevChannelHub($userId, $chatId, $msgId, $lang);
                break;
            case 'set':
                $this->conversation->set($userId, 'dc_set', null);
                $this->promptInput($chatId, $msgId, $this->translator->get('dc.prompt_channel', $lang), 'dc:hub', $lang);
                break;
            case 'rm':
                $this->dcRepo->removeChannel($userId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.deleted', $lang));
                $this->v3Panel->showDevChannelHub($userId, $chatId, $msgId, $lang);
                return;
            case 'lbl':
                $this->v3Panel->showDevChannelLabelPicker($userId, $chatId, $msgId, $lang);
                break;
            case 'el':
                $targetLang = $this->translator->normalizeLang($parts[2] ?? 'ar');
                $this->conversation->set($userId, 'dc_lbl', null, ['lang' => $targetLang]);
                $this->promptInput($chatId, $msgId, $this->translator->get('dc.prompt_label', $lang, ['lang' => Translator::LABELS[$targetLang] ?? strtoupper($targetLang)]), 'dc:hub', $lang);
                break;
            case 'prev':
                $dc = $this->dcRepo->get();
                $url = trim((string) ($dc['channel_url'] ?? ''));
                if (!InputSanitizer::isSafeHttpUrl($url)) {
                    $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.none', $lang), true);
                    return;
                }
                $labels = $this->dcRepo->decodeLabels(is_string($dc['labels_json'] ?? null) ? $dc['labels_json'] : null);
                $label = $labels[$lang] ?? $labels['ar'] ?? $labels['en'] ?? $this->translator->get('dc.default_label', $lang);
                $kb = Keyboard::make()->row([Keyboard::url($label, $url)])->back($this->translator->get('common.back', $lang), 'dc:hub');
                $this->bot->sendMessage($chatId, $this->translator->get('dc.preview_text', $lang), ['reply_markup' => $kb->toArray()]);
                break;
            default:
                $this->v3Panel->showDevChannelHub($userId, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleAdminV3Route(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        if (!$this->auth->isSuperAdmin($userId)) {
            $this->bot->answerCallbackQuery($cbId, $this->translator->get('bot.super_only', $lang), true);
            return;
        }
        $sub = $parts[1] ?? 'admins';
        switch ($sub) {
            case 'admins':
                $this->v3Panel->showGlobalAdmins($userId, $chatId, $msgId, $lang);
                break;
            case 'add':
                $this->conversation->set($userId, 'ad_add_admin', null);
                $this->promptInput($chatId, $msgId, $this->translator->get('ad.prompt_admin_id', $lang), 'ad:admins', $lang);
                break;
            case 'rm':
                $this->userRepo->setGlobalAdmin((int) ($parts[2] ?? 0), false);
                $this->v3Panel->showGlobalAdmins($userId, $chatId, $msgId, $lang);
                break;
            case 'bans':
                $this->v3Panel->showBannedUsers($userId, $chatId, $msgId, $lang);
                break;
            case 'ban':
                $this->conversation->set($userId, 'ad_ban_user', null);
                $this->promptInput($chatId, $msgId, $this->translator->get('ad.prompt_ban', $lang), 'ad:bans', $lang);
                break;
            case 'unb':
                $this->userRepo->setBotBanned((int) ($parts[2] ?? 0), false, null);
                $this->v3Panel->showBannedUsers($userId, $chatId, $msgId, $lang);
                break;
            case 'look':
                $this->conversation->set($userId, 'ad_lookup_user', null);
                $this->promptInput($chatId, $msgId, $this->translator->get('ad.prompt_lookup', $lang), 'ad:bans', $lang);
                break;
            case 'logs':
                $this->v3Panel->showActivityLogs($userId, $chatId, $msgId, $lang);
                break;
            case 'errs':
                $this->v3Panel->showErrorLogs($userId, $chatId, $msgId, $lang);
                break;
            case 'gar':
                $curr = $this->settingsRepo->getBotSetting('global_auto_replies_enabled', '1');
                $this->settingsRepo->setBotSetting('global_auto_replies_enabled', $curr === '1' ? '0' : '1', $userId, 'bool');
                $this->v3Panel->showAutoRepliesList(0, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleAutoReplyRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        $gid = (int) ($parts[1] ?? 0);
        if ($gid === 0) {
            if (!$this->auth->isSuperAdmin($userId)) {
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('bot.super_only', $lang), true);
                return;
            }
        } elseif (!$this->requireManage($cbId, $gid, $userId, $lang)) {
            return;
        }
        $scopeChatId = $gid === 0 ? null : $gid;
        $sub = $parts[2] ?? 'list';
        switch ($sub) {
            case 'add':
                $this->conversation->set($userId, 'ar_add', $scopeChatId, ['scope_gid' => $gid]);
                $this->promptInput($chatId, $msgId, $this->translator->get('ar.prompt_add', $lang), "ar:{$gid}:list", $lang);
                break;
            case 'd':
                $this->v3Panel->showAutoReplyDetail($gid, (int) ($parts[3] ?? 0), $chatId, $msgId, $lang);
                break;
            case 't':
                $rid = (int) ($parts[3] ?? 0);
                $this->arRepo->toggleEnabled($rid, $scopeChatId);
                $this->v3Panel->showAutoReplyDetail($gid, $rid, $chatId, $msgId, $lang);
                break;
            case 'm':
                $rid = (int) ($parts[3] ?? 0);
                $this->arRepo->toggleReplyMode($rid, $scopeChatId);
                $this->v3Panel->showAutoReplyDetail($gid, $rid, $chatId, $msgId, $lang);
                break;
            case 'del':
                $this->arRepo->deleteTrigger((int) ($parts[3] ?? 0), $scopeChatId);
                $this->bot->answerCallbackQuery($cbId, $this->translator->get('common.deleted', $lang));
                $this->v3Panel->showAutoRepliesList($gid, $chatId, $msgId, $lang);
                return;
            case 'resp':
                $rid = (int) ($parts[3] ?? 0);
                $this->conversation->set($userId, 'ar_add_resp', $scopeChatId, ['scope_gid' => $gid, 'reply_id' => $rid]);
                $this->promptInput($chatId, $msgId, $this->translator->get('ar.prompt_resp', $lang), "ar:{$gid}:d:{$rid}", $lang);
                break;
            case 'exp':
                $json = $this->arRepo->exportJson($scopeChatId);
                $snippet = mb_substr($json, 0, 3800, 'UTF-8');
                $this->bot->sendMessage($chatId, '<pre>' . InputSanitizer::escapeHtml($snippet) . '</pre>');
                break;
            case 'imp':
                $this->conversation->set($userId, 'ar_import', $scopeChatId, ['scope_gid' => $gid]);
                $this->promptInput($chatId, $msgId, $this->translator->get('ar.prompt_import', $lang), "ar:{$gid}:list", $lang);
                break;
            default:
                $this->v3Panel->showAutoRepliesList($gid, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleProfanityExcRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        $gid = (int) ($parts[1] ?? 0);
        if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
            return;
        }
        $sub = $parts[2] ?? 'list';
        if ($sub === 'add') {
            $this->conversation->set($userId, 'pe_add', $gid);
            $this->promptInput($chatId, $msgId, $this->translator->get('prof.word_prompt', $lang), "pe:{$gid}:list", $lang);
        } elseif ($sub === 'del') {
            $this->settingsRepo->removeProfanityException($gid, (int) ($parts[3] ?? 0));
            $this->v3Panel->showProfanityExceptions($gid, $chatId, $msgId, $lang);
        } else {
            $this->v3Panel->showProfanityExceptions($gid, $chatId, $msgId, $lang);
        }
        $this->bot->answerCallbackQuery($cbId);
    }

    /** @param list<string> $parts */
    private function handleSocialAiRoute(array $parts, int $userId, int $chatId, ?int $msgId, string $cbId, string $lang): void
    {
        $gid = (int) ($parts[1] ?? 0);
        if (!$this->requireManage($cbId, $gid, $userId, $lang)) {
            return;
        }
        if ($this->socialRepo === null) {
            $this->bot->answerCallbackQuery($cbId);
            return;
        }
        $sub = $parts[2] ?? 'hub';
        switch ($sub) {
            case 't':
                $this->socialRepo->toggleField($gid, (string) ($parts[3] ?? 'is_enabled'));
                $this->v3Panel->showSocialAiHub($gid, $chatId, $msgId, $lang);
                break;
            case 'f':
                $pct = max(1, min(100, (int) ($parts[3] ?? 60)));
                $this->socialRepo->updateField($gid, 'frequency_pct', $pct);
                $this->v3Panel->showSocialAiHub($gid, $chatId, $msgId, $lang);
                break;
            case 'langs':
                $this->v3Panel->showSocialAiLangs($gid, $chatId, $msgId, $lang);
                break;
            case 'sl':
                $this->socialRepo->toggleAllowedLang($gid, (string) ($parts[3] ?? 'ar'));
                $this->v3Panel->showSocialAiLangs($gid, $chatId, $msgId, $lang);
                break;
            case 'pers':
                $this->conversation->set($userId, 'si_pers', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get('si.prompt_personality', $lang), "si:{$gid}:hub", $lang);
                break;
            case 'lim':
                $this->conversation->set($userId, 'si_lim', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get('si.prompt_limits', $lang), "si:{$gid}:hub", $lang);
                break;
            case 'ex':
                $this->conversation->set($userId, 'si_exempt', $gid);
                $this->promptInput($chatId, $msgId, $this->translator->get('si.prompt_exempt', $lang), "si:{$gid}:hub", $lang);
                break;
            default:
                $this->v3Panel->showSocialAiHub($gid, $chatId, $msgId, $lang);
                break;
        }
        $this->bot->answerCallbackQuery($cbId);
    }
}
