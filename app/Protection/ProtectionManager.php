<?php

declare(strict_types=1);

namespace App\Protection;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Protection\Advanced\AdvancedProtection;
use App\Protection\AntiFlood\AntiFloodProtection;
use App\Protection\AntiSpam\AntiSpamProtection;
use App\Protection\Captcha\CaptchaProtection;
use App\Protection\LinkProtection\LinkProtection;
use App\Protection\MediaProtection\MediaProtection;
use App\Protection\Profanity\ProfanityProtection;
use App\Security\Authorization;

/**
 * Orchestrates all independent protection modules in priority order.
 * Exempts real Telegram administrators and explicitly trusted/exempted users.
 */
final class ProtectionManager
{
    public function __construct(
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly Authorization $auth,
        private readonly CaptchaProtection $captcha,
        private readonly AntiFloodProtection $antiFlood,
        private readonly AntiSpamProtection $antiSpam,
        private readonly LinkProtection $linkProtection,
        private readonly MediaProtection $mediaProtection,
        private readonly ProfanityProtection $profanity,
        private readonly AdvancedProtection $advanced
    ) {}

    /**
     * Runs enabled protection checks against a group message.
     * Returns true if a protection module deleted/moderated the message.
     *
     * @param array<string, mixed> $message
     */
    public function processMessage(int $chatId, array $message, string $lang): bool
    {
        $settings = $this->settingsRepo->getProtection($chatId);

        // 1. Service message cleanup runs first regardless of sender
        if ($this->advanced->evaluateServiceCleanup($chatId, $message, $settings)) {
            return true;
        }

        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }

        // 2. Real Telegram admins & super admins bypass content protections
        if ($this->auth->isSuperAdmin($userId) || $this->auth->isTelegramAdmin($chatId, $userId)) {
            return false;
        }

        // 3. Pending text-based CAPTCHA response check
        $text = (string) ($message['text'] ?? '');
        if ($text !== '' && $this->captcha->handleTextAnswer($chatId, $userId, (int) ($message['message_id'] ?? 0), $text)) {
            return true;
        }

        // 4. Independent protection modules in priority order
        if ($this->advanced->evaluateAccount($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->antiFlood->evaluate($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->advanced->evaluateForward($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->mediaProtection->evaluate($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->linkProtection->evaluate($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->profanity->evaluate($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->advanced->evaluateMentions($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->antiSpam->evaluate($chatId, $message, $settings, $lang)) {
            return true;
        }
        if ($this->advanced->evaluateCustomRules($chatId, $message, $settings, $lang)) {
            return true;
        }

        return false;
    }
}
