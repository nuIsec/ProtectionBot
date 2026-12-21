<?php

declare(strict_types=1);

namespace App\AI;

use App\Moderation\DurationParser;

/**
 * Strict structured JSON parser for untrusted LLM outputs.
 * Never trusts raw model JSON — validates every key, enum, bound, and type.
 */
final class ActionParser
{
    public const ALLOWED_AUTO_ACTIONS = ['none', 'delete', 'warn', 'mute'];

    public const ALLOWED_ADMIN_ACTIONS = [
        'none', 'delete', 'warn', 'unwarn', 'mute', 'unmute', 'ban', 'unban', 'kick',
        'restrict_media', 'restrict_photos', 'restrict_videos', 'restrict_links', 'restrict_stickers',
    ];

    public const ALLOWED_CATEGORIES = ['none', 'insults', 'spam', 'scam', 'hate', 'nsfw', 'offtopic'];

    public const ALLOWED_LANGS = ['ar', 'en', 'es', 'zh', 'ru'];

    /** @var array<string, list<string>> */
    public const ALLOWED_CONFIG_FIELDS = [
        'protection' => [
            'media_enabled', 'media_block_photo', 'media_block_video', 'media_block_gif', 'media_block_sticker',
            'media_block_document', 'media_block_audio', 'media_block_voice', 'media_block_video_note',
            'media_block_contact', 'media_block_location', 'media_block_poll', 'media_block_new_members',
            'links_enabled', 'links_block_external', 'links_block_tg_invite', 'links_block_tg_channel',
            'links_block_tg_group', 'links_block_shorteners', 'links_check_redirects',
            'antispam_enabled', 'antiflood_enabled', 'antiraid_enabled', 'profanity_enabled',
            'account_enabled', 'forward_enabled', 'forward_block_all', 'forward_block_channels',
            'forward_block_bots', 'forward_block_users', 'mention_enabled', 'mention_block_mass_tag',
            'service_cleanup_enabled', 'service_delete_join', 'service_delete_leave', 'poll_protection_enabled',
            'custom_rules_enabled',
        ],
        'captcha' => ['is_enabled'],
        'welcome' => ['is_enabled'],
        'goodbye' => ['is_enabled'],
        'ai' => ['is_enabled'],
    ];

    /**
     * @return array{action: string, category: string, confidence: float, reason: string, language: string}
     */
    public function parseAutoModeration(string $rawJson, string $fallbackLang = 'ar'): array
    {
        $data = $this->decodeJsonObject($rawJson);
        $action = strtolower((string) ($data['action'] ?? 'none'));
        if (!in_array($action, self::ALLOWED_AUTO_ACTIONS, true)) {
            $action = 'none';
        }
        $category = strtolower((string) ($data['category'] ?? 'none'));
        if (!in_array($category, self::ALLOWED_CATEGORIES, true)) {
            $category = 'none';
        }
        $confidence = $this->clampConfidence($data['confidence'] ?? 0.0);
        $lang = strtolower((string) ($data['language'] ?? $fallbackLang));
        if (!in_array($lang, self::ALLOWED_LANGS, true)) {
            $lang = $fallbackLang;
        }
        $reason = mb_substr(trim((string) ($data['reason'] ?? '')), 0, 200, 'UTF-8');

        return [
            'action' => $action,
            'category' => $category,
            'confidence' => $confidence,
            'reason' => $reason,
            'language' => $lang,
        ];
    }

    /**
     * @return array{action: string, duration_seconds: int, delete_target: bool, reason: string, language: string, confirmation: string, confidence: float, needs_clarification: bool, clarification_question: string}
     */
    public function parseAdminCommand(string $rawJson, string $adminText, string $fallbackLang = 'ar'): array
    {
        $data = $this->decodeJsonObject($rawJson);
        $action = strtolower(trim((string) ($data['action'] ?? 'none')));
        if (!in_array($action, self::ALLOWED_ADMIN_ACTIONS, true)) {
            $action = 'none';
        }

        $duration = max(0, min((int) ($data['duration_seconds'] ?? 0), 365 * 86400));
        // If AI missed the duration in a natural-language command, cross-check with deterministic parser
        if ($duration === 0 && in_array($action, ['mute', 'ban', 'restrict_media', 'restrict_photos', 'restrict_videos', 'restrict_links', 'restrict_stickers'], true)) {
            $duration = DurationParser::parseToSeconds($adminText);
        }

        $lang = strtolower((string) ($data['language'] ?? $fallbackLang));
        if (!in_array($lang, self::ALLOWED_LANGS, true)) {
            $lang = $fallbackLang;
        }

        return [
            'action' => $action,
            'duration_seconds' => $duration,
            'delete_target' => !empty($data['delete_target']),
            'reason' => mb_substr(trim((string) ($data['reason'] ?? 'admin_ai_command')), 0, 200, 'UTF-8'),
            'language' => $lang,
            'confirmation' => mb_substr(trim((string) ($data['confirmation'] ?? '')), 0, 180, 'UTF-8'),
            'confidence' => $this->clampConfidence($data['confidence'] ?? 0.0),
            'needs_clarification' => !empty($data['needs_clarification']),
            'clarification_question' => mb_substr(trim((string) ($data['clarification_question'] ?? '')), 0, 240, 'UTF-8'),
        ];
    }

    /**
     * @return array{understood: bool, target: string, field: string, value: int, summary: string, confidence: float}|null
     */
    public function parsePrivateAssistant(string $rawJson): ?array
    {
        $data = $this->decodeJsonObject($rawJson);
        if (empty($data['understood'])) {
            return null;
        }
        $target = strtolower(trim((string) ($data['target'] ?? '')));
        $field = strtolower(trim((string) ($data['field'] ?? '')));
        if (!isset(self::ALLOWED_CONFIG_FIELDS[$target]) || !in_array($field, self::ALLOWED_CONFIG_FIELDS[$target], true)) {
            return null;
        }
        $value = ((int) ($data['value'] ?? 1)) === 1 ? 1 : 0;
        $summary = mb_substr(trim((string) ($data['summary'] ?? "{$field} = {$value}")), 0, 160, 'UTF-8');

        return [
            'understood' => true,
            'target' => $target,
            'field' => $field,
            'value' => $value,
            'summary' => $summary,
            'confidence' => $this->clampConfidence($data['confidence'] ?? 0.8),
        ];
    }

    /** @return array<string, mixed> */
    private function decodeJsonObject(string $raw): array
    {
        $trimmed = trim($raw);
        // Strip markdown code fences if a provider wrapped JSON in ```json ... ```
        $trimmed = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $trimmed);
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        // Fallback: extract first balanced JSON object
        if (preg_match('/\{.*\}/s', $trimmed, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    private function clampConfidence(mixed $value): float
    {
        if (!is_numeric($value)) {
            return 0.0;
        }
        return max(0.0, min(1.0, (float) $value));
    }
}
