<?php

declare(strict_types=1);

namespace App\Protection\AntiSpam;

use App\Database\Connection;
use App\Moderation\ModerationService;
use App\Security\InputSanitizer;

/**
 * Modular Anti-Spam protection:
 *  - Duplicate/repeated message detection
 *  - Promotional & advertisement keyword/pattern detection
 *  - Spam link heuristics
 *  - Repeated forwarding detection
 *  - Suspicious account indicators
 *  - Progressive moderation based on configurable threshold
 */
final class AntiSpamProtection
{
    public function __construct(
        private readonly Connection $db,
        private readonly ModerationService $moderation
    ) {}

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     * @return bool True if message was handled/blocked
     */
    public function evaluate(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['antispam_enabled'] ?? 0) !== 1) {
            return false;
        }

        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        $userName = trim((string) ($user['first_name'] ?? ''));
        $msgId = (int) ($message['message_id'] ?? 0);
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $norm = InputSanitizer::normalizeForMatching($text);

        $reason = null;

        // 1. Duplicate message detection (within 2 minutes)
        if ((int) ($settings['antispam_duplicate'] ?? 1) === 1 && mb_strlen($norm, 'UTF-8') >= 10) {
            $fp = hash('sha256', $norm);
            $dups = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'duplicate'
                   AND `fingerprint` = :fp AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 120 SECOND)",
                [':cid' => $chatId, ':uid' => $userId, ':fp' => $fp]
            ) ?? 0);

            $this->db->execute(
                "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`) VALUES (:cid, :uid, 'duplicate', :fp)",
                [':cid' => $chatId, ':uid' => $userId, ':fp' => $fp]
            );

            $threshold = max(2, (int) ($settings['antispam_threshold'] ?? 3));
            if ($dups + 1 >= $threshold) {
                $reason = 'duplicate_spam';
            }
        }

        // 2. Repeated forwards
        if ($reason === null && (int) ($settings['antispam_repeated_forward'] ?? 1) === 1 && $this->isForwarded($message)) {
            $fwds = (int) ($this->db->fetchColumn(
                "SELECT COUNT(*) FROM `flood_tracker`
                 WHERE `chat_id` = :cid AND `user_id` = :uid AND `event_type` = 'forward'
                   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)",
                [':cid' => $chatId, ':uid' => $userId]
            ) ?? 0);
            $this->db->execute(
                "INSERT INTO `flood_tracker` (`chat_id`, `user_id`, `event_type`, `fingerprint`) VALUES (:cid, :uid, 'forward', NULL)",
                [':cid' => $chatId, ':uid' => $userId]
            );
            if ($fwds + 1 >= max(2, (int) ($settings['antispam_threshold'] ?? 3))) {
                $reason = 'repeated_forward_spam';
            }
        }

        // 3. Advertisement & promotional detection (multilingual patterns)
        if ($reason === null && $text !== '' && ((int) ($settings['antispam_ads'] ?? 1) === 1 || (int) ($settings['antispam_promo'] ?? 1) === 1)) {
            if ($this->looksLikePromotion($norm)) {
                $reason = 'advertisement_spam';
            }
        }

        // 4. Spam link heuristics (money/crypto phishing keywords + URL)
        if ($reason === null && $text !== '' && (int) ($settings['antispam_links'] ?? 1) === 1) {
            if (preg_match('#https?://|t\.me/#i', $text) && preg_match('/\b(airdrop|crypto|giveaway|double your|earn \$|free usdt|whatsapp|اربح|استثمار|عملات|ربح مضمون|دولار يوميا|مجانا|gana dinero|免费领|заработок)\b/iu', $norm)) {
                $reason = 'spam_link';
            }
        }

        // 5. Suspicious account name containing promotional links
        if ($reason === null && (int) ($settings['antispam_suspicious_account'] ?? 1) === 1) {
            $fullName = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));
            if (preg_match('#t\.me/|https?://|@\w{5,}(bot|promo|ads|crypto)#i', $fullName) && preg_match('#https?://|t\.me/#i', $text)) {
                $reason = 'suspicious_account_spam';
            }
        }

        if ($reason === null) {
            return false;
        }

        $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'antispam');
        $action = (string) ($settings['antispam_action'] ?? 'warn');
        $muteMinutes = max(1, (int) ($settings['antispam_mute_minutes'] ?? 30));

        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, $userName, null, 'protection', $reason, $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, $userName, null, 'protection', $reason, $muteMinutes * 60, time(), 'all', $lang),
            'kick' => $this->moderation->kick($chatId, $userId, $userName, null, 'protection', $reason),
            'ban' => $this->moderation->ban($chatId, $userId, $userName, null, 'protection', $reason, 0),
            default => null,
        };

        return true;
    }

    /** @param array<string, mixed> $message */
    private function isForwarded(array $message): bool
    {
        return isset($message['forward_origin']) || isset($message['forward_from']) || isset($message['forward_from_chat']);
    }

    private function looksLikePromotion(string $norm): bool
    {
        $patterns = [
            '/\b(dm for promo|buy followers|cheap followers|guaranteed profit|passive income|click here to claim|limited time offer|join my channel)\b/i',
            '/(للاعلان تواصل|اعلان مدفوع|اشترك في قناتي|انضم لقناتنا|زيادة متابعين|اربح الان|وظيفة من المنزل|فرصة عمل|تواصل خاص|بيع حسابات)/u',
            '/(únete a mi canal|gana dinero fácil|síguenos)/iu',
            '/(加微信|免费领取|刷单|兼职日结|进群领)/u',
            '/(подписывайся|заработок без вложений|легкие деньги|накрутка)/iu',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $norm)) {
                return true;
            }
        }
        return false;
    }
}
