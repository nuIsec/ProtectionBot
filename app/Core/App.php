<?php

declare(strict_types=1);

namespace App\Core;

use App\Admin\AdminPanel;
use App\Admin\AiPanel;
use App\Admin\GroupPanel;
use App\Admin\UserManagement;
use App\Admin\V3AdminPanel;
use App\AI\ActionParser;
use App\AI\AIManager;
use App\AI\ContextManager;
use App\AI\ModerationEngine;
use App\AI\PermissionValidator;
use App\AI\PrivateAssistant;
use App\AI\Providers\GeminiProvider;
use App\AI\Providers\GroqProvider;
use App\AI\Providers\OpenRouterProvider;
use App\Database\Connection;
use App\Database\Repositories\AiRepository;
use App\Database\Repositories\AutoReplyRepository;
use App\Database\Repositories\BroadcastRepository;
use App\Database\Repositories\DevChannelRepository;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\MandatorySubRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\SettingsRepository;
use App\Database\Repositories\SocialAiRepository;
use App\Database\Repositories\StartScreenRepository;
use App\Database\Repositories\StatsRepository;
use App\Database\Repositories\UserRepository;
use App\Handlers\CallbackHandler;
use App\Handlers\GroupHandler;
use App\Handlers\MembershipHandler;
use App\Handlers\PrivateHandler;
use App\Languages\Translator;
use App\Logging\Logger;
use App\Moderation\ModerationService;
use App\Protection\Advanced\AdvancedProtection;
use App\Protection\AntiFlood\AntiFloodProtection;
use App\Protection\AntiRaid\AntiRaidProtection;
use App\Protection\AntiSpam\AntiSpamProtection;
use App\Protection\Captcha\CaptchaProtection;
use App\Protection\LinkProtection\LinkProtection;
use App\Protection\MediaProtection\MediaProtection;
use App\Protection\Profanity\ProfanityProtection;
use App\Protection\ProtectionManager;
use App\Security\Authorization;
use App\Security\CallbackGuard;
use App\Security\Crypto;
use App\Security\RateLimiter;
use App\Security\WebhookAuth;
use App\Services\AutoReplyService;
use App\Services\BroadcastService;
use App\Services\ConversationService;
use App\Services\MandatorySubMiddleware;
use App\Services\SchedulerService;
use App\Services\SocialInteractionService;
use App\Services\WelcomeService;
use App\Telegram\BotClient;
use App\Telegram\CommandRegistry;

/**
 * Application bootstrapper, service wiring, and Telegram update dispatcher.
 */
final class App
{
    public readonly Config $config;
    public readonly Connection $db;
    public readonly Logger $logger;
    public readonly BotClient $bot;
    public readonly WebhookAuth $webhookAuth;
    public readonly SchedulerService $scheduler;

    private readonly PrivateHandler $privateHandler;
    private readonly GroupHandler $groupHandler;
    private readonly CallbackHandler $callbackHandler;
    private readonly MembershipHandler $membershipHandler;

    public function __construct(string $basePath)
    {
        Env::load($basePath);
        $this->config = new Config(require $basePath . '/config/app.php');
        date_default_timezone_set((string) $this->config->get('timezone', 'Africa/Cairo'));

        $this->db = Connection::fromConfig($this->config);
        $this->logger = new Logger(
            $basePath . '/storage/logs',
            (string) $this->config->get('log_level', 'warning'),
            $this->db
        );

        $botToken = (string) $this->config->get('bot.token', '');
        $this->bot = new BotClient($botToken, $this->logger);
        $this->webhookAuth = new WebhookAuth((string) $this->config->get('webhook.secret', ''), $this->db);

        $defaultLang = (string) $this->config->get('default_language', 'ar');
        $translator = new Translator($basePath . '/languages', $defaultLang, $this->db);

        $crypto = new Crypto((string) $this->config->get('app_key', ''));
        $rateLimiter = new RateLimiter($this->db);
        $callbackGuard = new CallbackGuard($this->db);
        $conversation = new ConversationService($this->db);

        $userRepo = new UserRepository($this->db, $defaultLang);
        $groupRepo = new GroupRepository($this->db, $defaultLang);
        $settingsRepo = new SettingsRepository($this->db);
        $startScreenRepo = new StartScreenRepository($this->db);
        $modRepo = new ModerationRepository($this->db);
        $aiRepo = new AiRepository($this->db, $crypto);
        $statsRepo = new StatsRepository($this->db);
        $msubRepo = new MandatorySubRepository($this->db);
        $bcRepo = new BroadcastRepository($this->db);
        $arRepo = new AutoReplyRepository($this->db);
        $dcRepo = new DevChannelRepository($this->db);
        $socialRepo = new SocialAiRepository($this->db);

        $superAdmins = $this->config->get('bot.super_admin_ids', []);
        $superAdminList = is_array($superAdmins) ? $superAdmins : [];
        $auth = new Authorization($this->db, $this->bot, $superAdminList);
        $commandRegistry = new CommandRegistry($this->bot, $translator, $this->db, $superAdminList);

        // Derive bot numeric ID safely from token prefix (digits before colon)
        $botUserId = str_contains($botToken, ':') ? (int) explode(':', $botToken, 2)[0] : 0;

        $moderation = new ModerationService($this->bot, $modRepo, $settingsRepo, $groupRepo, $translator, $this->logger);
        $welcome = new WelcomeService($this->bot, $settingsRepo, $groupRepo, $modRepo, $translator);

        // Protection Center
        $captcha = new CaptchaProtection($this->db, $this->bot, $settingsRepo, $groupRepo, $modRepo, $moderation, $translator);
        $antiSpam = new AntiSpamProtection($this->db, $moderation);
        $antiFlood = new AntiFloodProtection($this->db, $moderation);
        $antiRaid = new AntiRaidProtection($this->db, $this->bot, $settingsRepo, $groupRepo, $modRepo, $moderation, $translator, $this->logger);
        $links = new LinkProtection($settingsRepo, $groupRepo, $moderation, (int) $this->config->get('security.url_redirect_timeout', 3));
        $media = new MediaProtection($this->db, $groupRepo, $moderation);
        $profanity = new ProfanityProtection($settingsRepo, $groupRepo, $moderation);
        $advanced = new AdvancedProtection($this->bot, $settingsRepo, $groupRepo, $moderation);

        $protectionMgr = new ProtectionManager(
            $settingsRepo, $groupRepo, $auth, $captcha, $antiFlood, $antiSpam, $links, $media, $profanity, $advanced
        );

        // AI System (Gemini, Groq, OpenRouter)
        $aiProviders = [
            new GeminiProvider(),
            new GroqProvider(),
            new OpenRouterProvider((string) $this->config->get('url', ''), (string) $this->config->get('name', 'Sentinel AI Guard')),
        ];
        $enabledMap = [
            'gemini' => (bool) $this->config->get('ai.providers.gemini.enabled', true),
            'groq' => (bool) $this->config->get('ai.providers.groq.enabled', true),
            'openrouter' => (bool) $this->config->get('ai.providers.openrouter.enabled', true),
        ];
        $aiManager = new AIManager(
            $aiProviders,
            $enabledMap,
            $aiRepo,
            $rateLimiter,
            $this->logger,
            (int) $this->config->get('ai.request_timeout', 15),
            (int) $this->config->get('ai.rate_limit_per_minute', 20)
        );
        $contextMgr = new ContextManager();
        $actionParser = new ActionParser();
        $permValidator = new PermissionValidator($auth, $aiRepo, $botUserId);
        $aiModeration = new ModerationEngine(
            $aiManager, $contextMgr, $actionParser, $permValidator, $aiRepo, $groupRepo,
            $settingsRepo, $modRepo, $moderation, $auth, $this->bot, $translator
        );
        $privateAssistant = new PrivateAssistant(
            $aiManager, $contextMgr, $actionParser, $groupRepo, $auth, $callbackGuard, $this->bot, $translator
        );

        // V3 & V4 Services
        $msubMiddleware = new MandatorySubMiddleware($this->bot, $msubRepo, $settingsRepo, $auth, $translator, $botUserId);
        $bcService = new BroadcastService($this->db, $this->bot, $bcRepo);
        $autoReplyService = new AutoReplyService($arRepo, $settingsRepo, $this->bot);
        $socialService = new SocialInteractionService($socialRepo, $aiRepo, $settingsRepo, $aiManager, $this->bot, $translator);

        // Telegram-only Inline Admin Panels
        $botName = (string) $this->config->get('name', 'Sentinel AI Guard');
        $adminPanel = new AdminPanel($this->bot, $groupRepo, $userRepo, $settingsRepo, $startScreenRepo, $statsRepo, $auth, $translator, $botName, $dcRepo);
        $groupPanel = new GroupPanel($adminPanel, $groupRepo, $settingsRepo, $statsRepo, $auth, $translator);
        $aiPanel = new AiPanel($adminPanel, $aiManager, $aiRepo, $groupRepo, $translator);
        $userMgmt = new UserManagement($adminPanel, $groupRepo, $modRepo, $userRepo, $translator);
        $v3Panel = new V3AdminPanel($adminPanel, $this->bot, $msubRepo, $bcRepo, $arRepo, $dcRepo, $settingsRepo, $userRepo, $statsRepo, $auth, $translator, $this->logger, $socialRepo);

        // Handlers
        $this->privateHandler = new PrivateHandler(
            $this->bot, $userRepo, $groupRepo, $settingsRepo, $startScreenRepo, $aiRepo, $aiManager, $privateAssistant,
            $conversation, $adminPanel, $groupPanel, $aiPanel, $userMgmt, $auth, $rateLimiter, $translator,
            $v3Panel, $msubMiddleware, $msubRepo, $bcRepo, $bcService, $arRepo, $dcRepo, $socialRepo
        );
        $this->groupHandler = new GroupHandler(
            $this->bot, $groupRepo, $userRepo, $settingsRepo, $protectionMgr, $aiModeration, $this->logger,
            $autoReplyService, $socialService, $msubMiddleware, $msubRepo, $auth, $translator
        );
        $this->callbackHandler = new CallbackHandler(
            $this->bot, $userRepo, $groupRepo, $settingsRepo, $startScreenRepo, $aiRepo, $aiManager, $moderation, $captcha,
            $conversation, $adminPanel, $groupPanel, $aiPanel, $userMgmt, $auth, $callbackGuard, $rateLimiter, $translator, $commandRegistry, $this->logger,
            $v3Panel, $msubMiddleware, $msubRepo, $bcRepo, $bcService, $arRepo, $dcRepo, $socialRepo, $welcome
        );
        $this->membershipHandler = new MembershipHandler(
            $this->db, $this->bot, $groupRepo, $userRepo, $settingsRepo, $antiRaid, $captcha, $welcome, $translator
        );

        // Scheduler (run via cron.php)
        $this->scheduler = new SchedulerService(
            $this->db, $this->bot, $moderation, $settingsRepo, $groupRepo, $rateLimiter, $callbackGuard,
            $conversation, $this->logger,
            (int) $this->config->get('retention.log_days', 30),
            (int) $this->config->get('retention.webhook_log_days', 7),
            $bcService
        );
    }

    /**
     * Dispatches a single verified Telegram Update array with idempotency and safe exception handling.
     *
     * @param array<string, mixed> $update
     */
    public function handleUpdate(array $update): void
    {
        $updateId = (int) ($update['update_id'] ?? 0);
        if ($updateId <= 0) {
            return;
        }

        [$type, $chatId, $userId] = $this->extractUpdateMeta($update);
        if (!$this->webhookAuth->claimUpdate($updateId, $type, $chatId, $userId)) {
            return; // Duplicate update_id — already processed
        }

        $start = (int) round(microtime(true) * 1000);
        $error = null;

        try {
            if (isset($update['callback_query']) && is_array($update['callback_query'])) {
                $this->callbackHandler->handle($update['callback_query']);
            } elseif (isset($update['my_chat_member']) && is_array($update['my_chat_member'])) {
                $this->membershipHandler->handleMyChatMember($update['my_chat_member']);
            } elseif (isset($update['chat_member']) && is_array($update['chat_member'])) {
                $this->membershipHandler->handleChatMember($update['chat_member']);
            } elseif (isset($update['message']) && is_array($update['message'])) {
                $msg = $update['message'];
                if (isset($msg['new_chat_members']) && is_array($msg['new_chat_members'])) {
                    foreach ($msg['new_chat_members'] as $newMember) {
                        if (is_array($newMember)) {
                            $this->membershipHandler->onMemberJoined((int) ($msg['chat']['id'] ?? 0), $newMember, $msg['from'] ?? []);
                        }
                    }
                    // Still allow service-message cleanup inside GroupHandler
                    $this->groupHandler->handle($msg);
                } elseif (isset($msg['left_chat_member']) && is_array($msg['left_chat_member'])) {
                    $this->membershipHandler->onMemberLeft((int) ($msg['chat']['id'] ?? 0), $msg['left_chat_member']);
                    $this->groupHandler->handle($msg);
                } else {
                    $chatType = (string) ($msg['chat']['type'] ?? '');
                    if ($chatType === 'private') {
                        $this->privateHandler->handle($msg);
                    } elseif (in_array($chatType, ['group', 'supergroup'], true)) {
                        $this->groupHandler->handle($msg);
                    }
                }
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $this->logger->error('Update processing failed', ['update_id' => $updateId, 'type' => $type, 'error' => $error]);
        } finally {
            $durationMs = (int) round(microtime(true) * 1000) - $start;
            $this->webhookAuth->markUpdateDone($updateId, $durationMs, $error);
        }
    }

    /**
     * @param array<string, mixed> $update
     * @return array{0: string, 1: int|null, 2: int|null}
     */
    private function extractUpdateMeta(array $update): array
    {
        if (isset($update['callback_query'])) {
            return ['callback_query', (int) ($update['callback_query']['message']['chat']['id'] ?? 0) ?: null, (int) ($update['callback_query']['from']['id'] ?? 0) ?: null];
        }
        if (isset($update['message'])) {
            return ['message', (int) ($update['message']['chat']['id'] ?? 0) ?: null, (int) ($update['message']['from']['id'] ?? 0) ?: null];
        }
        if (isset($update['edited_message'])) {
            return ['edited_message', (int) ($update['edited_message']['chat']['id'] ?? 0) ?: null, (int) ($update['edited_message']['from']['id'] ?? 0) ?: null];
        }
        if (isset($update['my_chat_member'])) {
            return ['my_chat_member', (int) ($update['my_chat_member']['chat']['id'] ?? 0) ?: null, (int) ($update['my_chat_member']['from']['id'] ?? 0) ?: null];
        }
        if (isset($update['chat_member'])) {
            return ['chat_member', (int) ($update['chat_member']['chat']['id'] ?? 0) ?: null, (int) ($update['chat_member']['from']['id'] ?? 0) ?: null];
        }
        return ['unknown', null, null];
    }
}
