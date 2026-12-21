<?php

declare(strict_types=1);

namespace App\Protection\Captcha;

use App\Database\Connection;
use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\ModerationRepository;
use App\Database\Repositories\SettingsRepository;
use App\Languages\Translator;
use App\Moderation\ModerationService;
use App\Telegram\BotClient;
use App\Telegram\Keyboard;
use App\Telegram\MessageFormatter;

/**
 * Full Join CAPTCHA & Verification System:
 * Supports math, random_number, text, button, multiple_choice, and custom_question challenges.
 * Restricts unverified members, enforces retries and timeouts, integrates with anti-raid escalation,
 * and supports trusted-user exemptions.
 */
final class CaptchaProtection
{
    public function __construct(
        private readonly Connection $db,
        private readonly BotClient $bot,
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationRepository $modRepo,
        private readonly ModerationService $moderation,
        private readonly Translator $translator
    ) {}

    /**
     * Initiates verification when a new member joins (if enabled or escalated by anti-raid).
     *
     * @param array<string, mixed> $member
     */
    public function challengeNewMember(int $chatId, array $member, bool $forceEscalate = false): bool
    {
        $cfg = $this->settingsRepo->getCaptcha($chatId);
        $enabled = ((int) ($cfg['is_enabled'] ?? 0) === 1) || $forceEscalate;
        if (!$enabled) {
            return false;
        }

        $userId = (int) ($member['id'] ?? 0);
        if ($userId <= 0 || !empty($member['is_bot'])) {
            return false;
        }

        if ((int) ($cfg['exempt_trusted'] ?? 1) === 1 && $this->groupRepo->isExempt($chatId, $userId, 'captcha')) {
            return false;
        }

        $lang = $this->translator->normalizeLang($this->groupRepo->getLanguage($chatId));
        $type = (string) ($cfg['captcha_type'] ?? 'math');
        if ($forceEscalate && $type === 'button') {
            $type = 'math'; // Escalate from simple button to math during an active raid
        }
        $timeout = max(30, min(600, (int) ($cfg['timeout_seconds'] ?? 120)));
        $maxAttempts = max(1, min(10, (int) ($cfg['max_attempts'] ?? 3)));

        $activeKey = "{$chatId}:{$userId}";
        $challenge = $this->buildChallenge($type, $cfg, $lang, $chatId, $userId);
        $answerHash = hash('sha256', mb_strtolower(trim($challenge['answer']), 'UTF-8'));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $timeout);

        // Atomic check-and-insert protected by transaction + UNIQUE `active_key` lock
        $challengeId = 0;
        try {
            $this->db->transaction(function () use ($chatId, $userId, $activeKey, $type, $answerHash, $maxAttempts, $expiresAt, &$challengeId): void {
                // Expire ONLY genuinely stale pending rows first
                $this->db->execute(
                    "UPDATE `captcha_challenges`
                     SET `status` = 'expired', `active_key` = NULL, `resolved_at` = UTC_TIMESTAMP()
                     WHERE `chat_id` = :cid AND `user_id` = :uid AND `status` = 'pending' AND `expires_at` <= UTC_TIMESTAMP()",
                    [':cid' => $chatId, ':uid' => $userId]
                );

                // If an active unexpired CAPTCHA already exists, DO NOT send a duplicate!
                $existing = $this->db->fetchOne(
                    "SELECT `id` FROM `captcha_challenges`
                     WHERE `chat_id` = :cid AND `user_id` = :uid AND `status` = 'pending'
                     LIMIT 1 FOR UPDATE",
                    [':cid' => $chatId, ':uid' => $userId]
                );
                if ($existing !== null) {
                    $challengeId = 0;
                    return;
                }

                $this->db->execute(
                    'INSERT INTO `captcha_challenges`
                        (`chat_id`, `user_id`, `challenge_type`, `expected_answer_hash`, `attempts`, `max_attempts`, `status`, `active_key`, `expires_at`)
                     VALUES (:cid, :uid, :type, :hash, 0, :max, "pending", :akey, :exp)',
                    [
                        ':cid' => $chatId,
                        ':uid' => $userId,
                        ':type' => $type,
                        ':hash' => $answerHash,
                        ':max' => $maxAttempts,
                        ':akey' => $activeKey,
                        ':exp' => $expiresAt,
                    ]
                );
                $challengeId = $this->db->lastInsertId();
            });
        } catch (\PDOException $e) {
            // Concurrent webhook delivery hit unique active_key lock — ignore duplicate cleanly
            if ($e->getCode() === '23000' || str_contains($e->getMessage(), '1062')) {
                return false;
            }
            throw $e;
        }

        if ($challengeId <= 0) {
            return false;
        }

        // Restrict user only once when creating a brand-new challenge
        if ((int) ($cfg['restrict_unverified'] ?? 1) === 1) {
            $this->bot->restrictChatMember($chatId, $userId, [
                'can_send_messages' => false,
                'can_send_audios' => false,
                'can_send_documents' => false,
                'can_send_photos' => false,
                'can_send_videos' => false,
                'can_send_video_notes' => false,
                'can_send_voice_notes' => false,
                'can_send_polls' => false,
                'can_send_other_messages' => false,
                'can_add_web_page_previews' => false,
                'can_change_info' => false,
                'can_invite_users' => false,
                'can_pin_messages' => false,
            ], 0);
        }

        $userName = trim((string) ($member['first_name'] ?? '') . ' ' . (string) ($member['last_name'] ?? ''));
        $mention = MessageFormatter::userMention($userId, $userName);
        $msgTemplate = !empty($cfg['custom_message'])
            ? (string) $cfg['custom_message']
            : $this->translator->get('cap.prompt_verify', $lang);

        $body = MessageFormatter::template($msgTemplate, [
            'user' => $mention,
            'seconds' => $timeout,
            'challenge' => $challenge['prompt'],
        ]);
        $body = MessageFormatter::applyDirection($body, $lang);

        $opts = [];
        if ($challenge['keyboard'] !== null) {
            $opts['reply_markup'] = $challenge['keyboard'];
        }

        $res = $this->bot->sendMessage($chatId, $body, $opts);
        if (($res['ok'] ?? false) === true && isset($res['result']['message_id'])) {
            $this->db->execute(
                'UPDATE `captcha_challenges` SET `message_id` = :mid WHERE `id` = :id',
                [':mid' => (int) $res['result']['message_id'], ':id' => $challengeId]
            );
        }

        $this->modRepo->scheduleTask(
            'captcha_expire',
            $chatId,
            $userId,
            ['challenge_id' => $challengeId],
            $expiresAt
        );

        return true;
    }

    /**
     * Handles inline button CAPTCHA clicks (`cap:{gid}:{uid}:{answer}`).
     */
    public function handleButtonAnswer(string $callbackId, int $chatId, int $targetUserId, int $clickingUserId, string $submittedAnswer, ?int $messageId): void
    {
        $lang = $this->translator->normalizeLang($this->groupRepo->getLanguage($chatId));

        if ($clickingUserId !== $targetUserId) {
            $this->bot->answerCallbackQuery($callbackId, $this->translator->get('cap.not_your_captcha', $lang), true);
            return;
        }

        $row = $this->db->fetchOne(
            "SELECT * FROM `captcha_challenges` WHERE `chat_id` = :cid AND `user_id` = :uid AND `status` = 'pending' ORDER BY `id` DESC LIMIT 1",
            [':cid' => $chatId, ':uid' => $targetUserId]
        );
        if ($row === null) {
            $this->bot->answerCallbackQuery($callbackId, $this->translator->get('common.expired', $lang), true);
            return;
        }

        $result = $this->verifyAnswer($row, $submittedAnswer, $lang);
        if ($result['passed']) {
            $this->bot->answerCallbackQuery($callbackId, $this->translator->get('cap.passed', $lang), false);
        } else {
            $this->bot->answerCallbackQuery($callbackId, $result['message'], true);
        }
    }

    /**
     * Handles text-based CAPTCHA responses (random_number, text, math fallback, custom_question).
     * Returns true if the message belonged to a pending CAPTCHA and was consumed.
     */
    public function handleTextAnswer(int $chatId, int $userId, int $messageId, string $text): bool
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM `captcha_challenges` WHERE `chat_id` = :cid AND `user_id` = :uid AND `status` = 'pending' ORDER BY `id` DESC LIMIT 1",
            [':cid' => $chatId, ':uid' => $userId]
        );
        if ($row === null) {
            return false;
        }

        // Delete the user's answer attempt to keep the group clean
        $this->bot->deleteMessage($chatId, $messageId);

        $lang = $this->translator->normalizeLang($this->groupRepo->getLanguage($chatId));
        $this->verifyAnswer($row, $text, $lang);
        return true;
    }

    /**
     * @param array<string, mixed> $challengeRow
     * @return array{passed: bool, message: string}
     */
    private function verifyAnswer(array $challengeRow, string $submitted, string $lang): array
    {
        $challengeId = (int) $challengeRow['id'];
        $chatId = (int) $challengeRow['chat_id'];
        $userId = (int) $challengeRow['user_id'];
        $maxAttempts = (int) $challengeRow['max_attempts'];
        $attempts = (int) $challengeRow['attempts'] + 1;

        $normalized = mb_strtolower(trim($submitted), 'UTF-8');
        $normalized = strtr($normalized, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $hash = hash('sha256', $normalized);

        // Reject expired challenges cleanly
        if (!empty($challengeRow['expires_at'])) {
            $expTs = strtotime((string) $challengeRow['expires_at'] . ' UTC');
            if ($expTs !== false && $expTs <= time()) {
                $this->db->execute(
                    "UPDATE `captcha_challenges` SET `status` = 'expired', `active_key` = NULL, `resolved_at` = UTC_TIMESTAMP()
                     WHERE `id` = :id AND `status` = 'pending'",
                    [':id' => $challengeId]
                );
                return ['passed' => false, 'message' => $this->translator->get('common.expired', $lang)];
            }
        }

        if (hash_equals((string) $challengeRow['expected_answer_hash'], $hash)) {
            $updated = $this->db->execute(
                "UPDATE `captcha_challenges` SET `status` = 'passed', `active_key` = NULL, `attempts` = :att, `resolved_at` = UTC_TIMESTAMP()
                 WHERE `id` = :id AND `status` = 'pending'",
                [':att' => $attempts, ':id' => $challengeId]
            );
            if ($updated === 0) {
                return ['passed' => false, 'message' => $this->translator->get('common.expired', $lang)];
            }
            $this->modRepo->cancelPendingTasks('captcha_expire', $chatId, $userId);

            // Restore permissions
            $this->moderation->unmute($chatId, $userId, '', null, 'captcha');

            $cfg = $this->settingsRepo->getCaptcha($chatId);
            if ((int) ($cfg['delete_captcha_on_pass'] ?? 1) === 1 && !empty($challengeRow['message_id'])) {
                $this->bot->deleteMessage($chatId, (int) $challengeRow['message_id']);
            }
            return ['passed' => true, 'message' => $this->translator->get('cap.passed', $lang)];
        }

        if ($attempts >= $maxAttempts) {
            $updated = $this->db->execute(
                "UPDATE `captcha_challenges` SET `status` = 'failed', `active_key` = NULL, `attempts` = :att, `resolved_at` = UTC_TIMESTAMP()
                 WHERE `id` = :id AND `status` = 'pending'",
                [':att' => $attempts, ':id' => $challengeId]
            );
            if ($updated === 0) {
                return ['passed' => false, 'message' => $this->translator->get('common.expired', $lang)];
            }
            $this->modRepo->cancelPendingTasks('captcha_expire', $chatId, $userId);
            if (!empty($challengeRow['message_id'])) {
                $this->bot->deleteMessage($chatId, (int) $challengeRow['message_id']);
            }

            $cfg = $this->settingsRepo->getCaptcha($chatId);
            $failAction = (string) ($cfg['fail_action'] ?? 'kick');
            if ($failAction === 'mute') {
                $mins = max(1, (int) ($cfg['fail_mute_minutes'] ?? 60));
                $this->moderation->mute($chatId, $userId, '', null, 'captcha', 'captcha_failed', $mins * 60);
            } elseif ($failAction === 'ban') {
                $this->moderation->ban($chatId, $userId, '', null, 'captcha', 'captcha_failed', 0);
            } else {
                $this->moderation->kick($chatId, $userId, '', null, 'captcha', 'captcha_failed');
            }
            return ['passed' => false, 'message' => $this->translator->get('cap.failed_action', $lang)];
        }

        $this->db->execute(
            "UPDATE `captcha_challenges` SET `attempts` = :att WHERE `id` = :id AND `status` = 'pending'",
            [':att' => $attempts, ':id' => $challengeId]
        );
        $left = max(0, $maxAttempts - $attempts);
        return ['passed' => false, 'message' => $this->translator->get('cap.wrong_attempt', $lang, ['left' => $left])];
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array{prompt: string, answer: string, keyboard: array<string, mixed>|null}
     */
    private function buildChallenge(string $type, array $cfg, string $lang, int $chatId, int $userId): array
    {
        switch ($type) {
            case 'button':
                $label = !empty($cfg['button_label']) ? (string) $cfg['button_label'] : $this->translator->get('cap.button_default', $lang);
                $kb = Keyboard::make()->row([Keyboard::btn($label, "cap:{$chatId}:{$userId}:ok")]);
                return ['prompt' => $label, 'answer' => 'ok', 'keyboard' => $kb->toArray()];

            case 'random_number':
                $code = (string) random_int(1000, 9999);
                $choices = [$code];
                while (count($choices) < 4) {
                    $c = (string) random_int(1000, 9999);
                    if (!in_array($c, $choices, true)) {
                        $choices[] = $c;
                    }
                }
                shuffle($choices);
                $btns = array_map(static fn(string $c): array => Keyboard::btn($c, "cap:{$chatId}:{$userId}:{$c}"), $choices);
                $kb = Keyboard::make()->row(array_slice($btns, 0, 2))->row(array_slice($btns, 2, 2));
                return ['prompt' => "<code>{$code}</code>", 'answer' => $code, 'keyboard' => $kb->toArray()];

            case 'text':
                $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                $code = '';
                for ($i = 0; $i < 5; $i++) {
                    $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                }
                return ['prompt' => "<code>{$code}</code>", 'answer' => $code, 'keyboard' => null];

            case 'multiple_choice':
                $a = random_int(3, 19);
                $b = random_int(2, 15);
                $ans = $a + $b;
                $opts = [$ans, $ans + random_int(1, 5), max(1, $ans - random_int(1, 4)), $ans + random_int(6, 9)];
                $opts = array_values(array_unique($opts));
                while (count($opts) < 4) {
                    $opts[] = $ans + count($opts) + 2;
                }
                shuffle($opts);
                $btns = array_map(static fn(int $v): array => Keyboard::btn((string) $v, "cap:{$chatId}:{$userId}:{$v}"), $opts);
                $kb = Keyboard::make()->row(array_slice($btns, 0, 2))->row(array_slice($btns, 2, 2));
                return ['prompt' => "<b>{$a} + {$b} = ?</b>", 'answer' => (string) $ans, 'keyboard' => $kb->toArray()];

            case 'custom_question':
                $q = !empty($cfg['custom_question']) ? (string) $cfg['custom_question'] : '2 + 2 = ?';
                $a = !empty($cfg['custom_answer']) ? (string) $cfg['custom_answer'] : '4';
                return ['prompt' => "<b>{$q}</b>", 'answer' => $a, 'keyboard' => null];

            case 'math':
            default:
                $a = random_int(2, 12);
                $b = random_int(2, 12);
                $ans = $a + $b;
                $choices = [$ans];
                while (count($choices) < 4) {
                    $cand = max(1, $ans + random_int(-5, 6));
                    if (!in_array($cand, $choices, true)) {
                        $choices[] = $cand;
                    }
                }
                shuffle($choices);
                $btns = array_map(static fn(int $v): array => Keyboard::btn((string) $v, "cap:{$chatId}:{$userId}:{$v}"), $choices);
                $kb = Keyboard::make()->row(array_slice($btns, 0, 2))->row(array_slice($btns, 2, 2));
                return ['prompt' => "<b>{$a} + {$b} = ?</b>", 'answer' => (string) $ans, 'keyboard' => $kb->toArray()];
        }
    }
}
