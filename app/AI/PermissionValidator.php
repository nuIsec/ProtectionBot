<?php

declare(strict_types=1);

namespace App\AI;

use App\Database\Repositories\AiRepository;
use App\Security\Authorization;

/**
 * Mandatory deterministic 8-point authorization layer for EVERY AI-generated moderation action.
 * AI can NEVER bypass Telegram admin permissions, group isolation, or bot permission boundaries.
 */
final class PermissionValidator
{
    public function __construct(
        private readonly Authorization $auth,
        private readonly AiRepository $aiRepo,
        private readonly int $botUserId = 0
    ) {}

    /**
     * Validates an admin-requested AI moderation action.
     *
     * @param array<string, mixed> $aiSettings
     * @return array{allowed: bool, code: string, reason: string}
     */
    public function validateAdminRequestedAction(
        int $chatId,
        int $actorUserId,
        int $targetUserId,
        string $action,
        array $aiSettings
    ): array {
        // 1. Valid requesting user ID & current group ID isolation
        if ($chatId >= 0 || $actorUserId <= 0) {
            return $this->deny('invalid_context', 'Invalid group or actor context.');
        }

        // 2. Check group AI status & mode (B/C/D permit admin requests; mode A is autonomous only)
        if ((int) ($aiSettings['is_enabled'] ?? 0) !== 1) {
            return $this->deny('ai_disabled', 'AI is disabled for this group.');
        }
        $mode = (string) ($aiSettings['mode'] ?? 'admin_requested');
        if ($mode === 'autonomous') {
            return $this->deny('mode_disallows_request', 'Group AI is in autonomous-only mode.');
        }

        // 3. Action must be in strict allowlist
        if ($action === 'none' || !in_array($action, ActionParser::ALLOWED_ADMIN_ACTIONS, true)) {
            return $this->deny('invalid_action', 'Requested action is not allowed.');
        }

        // 4. Target user validity & never target self or real Telegram admins
        if ($targetUserId <= 0 || $targetUserId === $actorUserId) {
            return $this->deny('invalid_target', 'Invalid target user.');
        }
        if ($this->botUserId > 0 && $targetUserId === $this->botUserId) {
            return $this->deny('cannot_target_bot', 'Cannot moderate the bot itself.');
        }
        if ($this->auth->isTelegramAdmin($chatId, $targetUserId)) {
            return $this->deny('cannot_target_admin', 'Cannot moderate a Telegram administrator.');
        }

        // 5. Real Telegram administrator status / bot-level permissions
        $isSuper = $this->auth->isSuperAdmin($actorUserId);
        $isRealAdmin = $this->auth->isTelegramAdmin($chatId, $actorUserId);

        if ($mode === 'selected_moderators') {
            $cap = $this->mapActionToCapability($action);
            if (!$isSuper && !$this->auth->isGroupOwner($chatId, $actorUserId) && !$this->aiRepo->hasExplicitAiPermission($chatId, $actorUserId, $cap)) {
                return $this->deny('not_selected_moderator', 'User is not explicitly authorized for AI actions in this group.');
            }
        } else {
            // Mode B (admin_requested) or Mode D (hybrid)
            if (!$isSuper && !$isRealAdmin) {
                $cap = $this->mapActionToCapability($action);
                if (!$this->aiRepo->hasExplicitAiPermission($chatId, $actorUserId, $cap)) {
                    return $this->deny('not_authorized', 'Requesting user lacks Telegram administrator status.');
                }
            }
        }

        // 6. Verify actor actually has the corresponding moderation permission
        $normAction = str_starts_with($action, 'restrict_') ? 'restrict_media' : $action;
        if (!$isSuper && !$this->auth->hasModPermission($chatId, $actorUserId, $normAction)) {
            return $this->deny('missing_actor_perm', 'Requesting user lacks permission for this action.');
        }

        // 7. Verify bot's own real Telegram permission in this group
        if ($this->botUserId > 0 && !$this->auth->canBotPerform($chatId, $this->botUserId, $normAction)) {
            return $this->deny('missing_bot_perm', 'Bot lacks the required Telegram permission in this group.');
        }

        return ['allowed' => true, 'code' => 'ok', 'reason' => 'authorized'];
    }

    /**
     * Validates an autonomous AI moderation decision.
     *
     * @param array<string, mixed> $aiSettings
     * @return array{allowed: bool, code: string, reason: string}
     */
    public function validateAutonomousAction(
        int $chatId,
        int $targetUserId,
        string $action,
        string $category,
        float $confidence,
        array $aiSettings
    ): array {
        if ($chatId >= 0 || $targetUserId <= 0) {
            return $this->deny('invalid_context', 'Invalid chat or target.');
        }
        if ((int) ($aiSettings['is_enabled'] ?? 0) !== 1) {
            return $this->deny('ai_disabled', 'AI disabled.');
        }
        $mode = (string) ($aiSettings['mode'] ?? 'admin_requested');
        if (!in_array($mode, ['autonomous', 'hybrid'], true)) {
            return $this->deny('mode_not_autonomous', 'Autonomous mode not enabled.');
        }
        if (!in_array($action, ActionParser::ALLOWED_AUTO_ACTIONS, true) || $action === 'none') {
            return $this->deny('no_action', 'No action requested.');
        }
        if ($category === 'none' || (int) ($aiSettings["mod_{$category}"] ?? 0) !== 1) {
            return $this->deny('category_disabled', 'Moderation category not enabled.');
        }
        if ((int) ($aiSettings['exempt_admins'] ?? 1) === 1 && ($this->auth->isSuperAdmin($targetUserId) || $this->auth->isTelegramAdmin($chatId, $targetUserId))) {
            return $this->deny('admin_exempt', 'Administrators are exempted.');
        }
        $minConf = max(0.5, min(0.99, (float) ($aiSettings['min_confidence'] ?? 0.75)));
        if ($confidence < $minConf) {
            return $this->deny('low_confidence', 'Confidence below threshold — escalate to admin.');
        }
        return ['allowed' => true, 'code' => 'ok', 'reason' => 'authorized'];
    }

    private function mapActionToCapability(string $action): string
    {
        return match ($action) {
            'delete' => 'can_delete',
            'warn', 'unwarn' => 'can_warn',
            'mute', 'unmute' => 'can_mute',
            'ban', 'unban', 'kick' => 'can_ban',
            'restrict_links' => 'can_restrict_links',
            'restrict_media', 'restrict_photos', 'restrict_videos', 'restrict_stickers' => 'can_restrict_media',
            default => 'can_request_moderation',
        };
    }

    /** @return array{allowed: bool, code: string, reason: string} */
    private function deny(string $code, string $reason): array
    {
        return ['allowed' => false, 'code' => $code, 'reason' => $reason];
    }
}
