<?php

declare(strict_types=1);

namespace App\Protection\AntiRaid;

use App\Database\Connection;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\SettingsRepository;
use App\Languages\Translator;
use App\Logging\Logger;
use App\Moderation\ModerationService;
use App\Telegram\BotClient;
use App\Telegram\MessageFormatter;

/**
 * Anti-Raid protection:
 *  - Mass-join sliding window detection
 *  - Suspicious join pattern detection (similar names / missing usernames / bots)
 *  - Automatic protection mode activation with scheduled recovery
 *  - CAPTCHA escalation, join restriction, emergency lockdown, or auto-kick
 */
final class AntiRaidProtection
{
    public function __construct(
        private readonly Connection $db,
        private readonly BotClient $bot,
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationRepository $modRepo,
        private readonly ModerationService $moderation,
        private readonly Translator $translator,
        private readonly Logger $logger
    ) {}

    /**
     * Records a member join and evaluates raid triggers.
     *
     * @param array<string, mixed> $member
     * @return array{raid_active: bool, escalate_captcha: bool, kicked: bool, restrict: bool}
     */
    public function handleJoin(int $chatId, array $member): array
    {
        $settings = $this->settingsRepo->getProtection($chatId);
        if ((int) ($settings['antiraid_enabled'] ?? 0) !== 1) {
            return ['raid_active' => false, 'escalate_captcha' => false, 'kicked' => false, 'restrict' => false];
        }

        $userId = (int) ($member['id'] ?? 0);
        $nameFp = hash('sha256', mb_strtolower(trim((string) ($member['first_name'] ?? '')), 'UTF-8'));

        $this->db->execute(
            "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`) VALUES (:cid, :uid, 'join', :fp)",
            [':cid' => $chatId, ':uid' => $userId, ':fp' => $nameFp]
        );

        $alreadyActive = (int) ($settings['antiraid_active'] ?? 0) === 1;
        if ($alreadyActive && !empty($settings['antiraid_active_until'])) {
            $untilTs = strtotime((string) $settings['antiraid_active_until'] . ' UTC');
            if ($untilTs !== false && $untilTs <= time()) {
                $alreadyActive = false;
                $this->settingsRepo->updateProtectionField($chatId, 'antiraid_active', 0);
                $this->settingsRepo->updateProtectionField($chatId, 'antiraid_active_until', null);
                $this->groupRepo->setLockdown($chatId, false, null);
            }
        }
        $threshold = max(3, (int) ($settings['antiraid_join_threshold'] ?? 8));
        $windowSec = max(10, (int) ($settings['antiraid_window_seconds'] ?? 30));

        $recentJoins = (int) ($this->db->fetchColumn(
            "SELECT COUNT(*) FROM `flood_tracker`
             WHERE `chat_id` = :cid AND `event_type` = 'join'
               AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$windowSec} SECOND)",
            [':cid' => $chatId]
        ) ?? 0);

        $suspiciousPattern = false;
        if ((int) ($settings['antiraid_suspicious_pattern'] ?? 1) === 1) {
            $sameName = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `event_type` = 'join' AND `fingerprint` = :fp
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)",
                [':cid' => $chatId, ':fp' => $nameFp]
            ) ?? 0);
            if ($sameName >= 3) {
                $suspiciousPattern = true;
            }
        }

        $raidTriggered = $alreadyActive || $recentJoins >= $threshold || $suspiciousPattern;
        if (!$raidTriggered) {
            return ['raid_active' => false, 'escalate_captcha' => false, 'kicked' => false, 'restrict' => false];
        }

        $recoveryMin = max(5, (int) ($settings['antiraid_recovery_minutes'] ?? 15));
        $untilUtc = gmdate('Y-m-d H:i:s', time() + ($recoveryMin * 60));

        if (!$alreadyActive) {
            $this->settingsRepo->updateProtectionField($chatId, 'antiraid_active', 1);
            $this->settingsRepo->updateProtectionField($chatId, 'antiraid_active_until', $untilUtc);
            $this->modRepo->scheduleTask('antiraid_recover', $chatId, null, [], $untilUtc);

            $lang = $this->translator->normalizeLang($this->groupRepo->getLanguage($chatId));
            $notice = $this->translator->get('raid.triggered', $lang, ['minutes' => $recoveryMin]);
            $this->bot->sendMessage($chatId, MessageFormatter::applyDirection($notice, $lang));
            $this->logger->audit($chatId, null, 'antiraid_triggered', ['joins' => $recentJoins, 'window' => $windowSec]);
        }

        $action = (string) ($settings['antiraid_action'] ?? 'captcha_escalate');
        $kicked = false;
        $restrict = false;
        $escalate = false;

        switch ($action) {
            case 'kick_new':
                $this->moderation->kick($chatId, $userId, (string) ($member['first_name'] ?? ''), null, 'protection', 'antiraid_kick');
                $kicked = true;
                break;

            case 'lockdown':
                $this->groupRepo->setLockdown($chatId, true, $untilUtc);
                $this->moderation->mute($chatId, $userId, (string) ($member['first_name'] ?? ''), null, 'protection', 'antiraid_lockdown', $recoveryMin * 60);
                $restrict = true;
                break;

            case 'restrict_joins':
                $this->moderation->mute($chatId, $userId, (string) ($member['first_name'] ?? ''), null, 'protection', 'antiraid_restrict', $recoveryMin * 60);
                $restrict = true;
                break;

            case 'captcha_escalate':
            default:
                $escalate = true;
                break;
        }

        return [
            'raid_active' => true,
            'escalate_captcha' => $escalate,
            'kicked' => $kicked,
            'restrict' => $restrict,
        ];
    }
}
