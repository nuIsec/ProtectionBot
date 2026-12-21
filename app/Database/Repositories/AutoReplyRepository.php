<?php

declare(strict_types=1);

namespace App\Database\Repositories;

use App\Database\Connection;
use App\Security\InputSanitizer;

final class AutoReplyRepository
{
    public function __construct(private readonly Connection $db) {}

    /** @return list<array<string, mixed>> */
    public function listTriggers(?int $chatId, int $limit = 50): array
    {
        if ($chatId === null) {
            return $this->db->fetchAll(
                "SELECT ar.*, (SELECT COUNT(*) FROM `auto_reply_responses` r WHERE r.reply_id = ar.id) AS resp_count
                 FROM `auto_replies` ar WHERE ar.`chat_id` IS NULL ORDER BY ar.`id` DESC LIMIT {$limit}"
            );
        }
        return $this->db->fetchAll(
            "SELECT ar.*, (SELECT COUNT(*) FROM `auto_reply_responses` r WHERE r.reply_id = ar.id) AS resp_count
             FROM `auto_replies` ar WHERE ar.`chat_id` = :cid ORDER BY ar.`id` DESC LIMIT {$limit}",
            [':cid' => $chatId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function getActiveTriggersForGroup(int $chatId): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `auto_replies`
             WHERE `is_enabled` = 1 AND (`chat_id` = :cid OR `chat_id` IS NULL)
             ORDER BY (`chat_id` IS NOT NULL) DESC, CHAR_LENGTH(`normalized_trigger`) DESC",
            [':cid' => $chatId]
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `auto_replies` WHERE `id` = :id', [':id' => $id]);
    }

    /** @return list<array<string, mixed>> */
    public function getResponses(int $replyId, ?string $lang = null): array
    {
        if ($lang !== null) {
            $rows = $this->db->fetchAll(
                'SELECT * FROM `auto_reply_responses` WHERE `reply_id` = :rid AND (`language_code` = :lang OR `language_code` IS NULL) ORDER BY `id` ASC',
                [':rid' => $replyId, ':lang' => $lang]
            );
            if ($rows !== []) {
                return $rows;
            }
        }
        return $this->db->fetchAll('SELECT * FROM `auto_reply_responses` WHERE `reply_id` = :rid ORDER BY `id` ASC', [':rid' => $replyId]);
    }

    public function addTrigger(
        ?int $chatId,
        string $trigger,
        string $matchType,
        ?string $lang,
        string $replyMode,
        ?int $addedBy
    ): ?int {
        $clean = InputSanitizer::cleanText($trigger, 240);
        if ($clean === '') {
            return null;
        }
        if (!in_array($matchType, ['contains', 'exact', 'starts_with', 'regex'], true)) {
            $matchType = 'contains';
        }
        if ($matchType === 'regex' && !InputSanitizer::isSafeRegex($clean)) {
            return null;
        }
        if (!in_array($replyMode, ['reply', 'message'], true)) {
            $replyMode = 'reply';
        }
        $norm = $matchType === 'regex' ? $clean : InputSanitizer::normalizeForMatching($clean);
        if ($norm === '') {
            return null;
        }
        $this->db->execute(
            'INSERT INTO `auto_replies` (`chat_id`, `trigger_text`, `normalized_trigger`, `match_type`, `language_code`, `reply_mode`, `is_enabled`, `added_by`)
             VALUES (:cid, :tr, :norm, :mt, :lang, :rm, 1, :by)',
            [
                ':cid' => $chatId,
                ':tr' => $clean,
                ':norm' => $norm,
                ':mt' => $matchType,
                ':lang' => $lang,
                ':rm' => $replyMode,
                ':by' => $addedBy,
            ]
        );
        return $this->db->lastInsertId();
    }

    public function addResponse(int $replyId, string $text, ?string $lang = null): bool
    {
        $clean = InputSanitizer::cleanText($text, 2000);
        if ($clean === '' || $this->find($replyId) === null) {
            return false;
        }
        $this->db->execute(
            'INSERT INTO `auto_reply_responses` (`reply_id`, `response_text`, `language_code`) VALUES (:rid, :txt, :lang)',
            [':rid' => $replyId, ':txt' => $clean, ':lang' => $lang]
        );
        return true;
    }

    public function removeResponse(int $responseId, int $replyId): void
    {
        $this->db->execute('DELETE FROM `auto_reply_responses` WHERE `id` = :id AND `reply_id` = :rid', [':id' => $responseId, ':rid' => $replyId]);
    }

    public function toggleEnabled(int $id, ?int $chatId): bool
    {
        $row = $this->find($id);
        if ($row === null) {
            return false;
        }
        if ($chatId !== null && (int) ($row['chat_id'] ?? 0) !== $chatId) {
            return false;
        }
        $next = ((int) ($row['is_enabled'] ?? 1)) === 1 ? 0 : 1;
        $this->db->execute('UPDATE `auto_replies` SET `is_enabled` = :st WHERE `id` = :id', [':st' => $next, ':id' => $id]);
        return $next === 1;
    }

    public function toggleReplyMode(int $id, ?int $chatId): void
    {
        $row = $this->find($id);
        if ($row === null) {
            return;
        }
        if ($chatId !== null && (int) ($row['chat_id'] ?? 0) !== $chatId) {
            return;
        }
        $next = ($row['reply_mode'] ?? 'reply') === 'reply' ? 'message' : 'reply';
        $this->db->execute('UPDATE `auto_replies` SET `reply_mode` = :rm WHERE `id` = :id', [':rm' => $next, ':id' => $id]);
    }

    public function deleteTrigger(int $id, ?int $chatId): void
    {
        if ($chatId === null) {
            $this->db->execute('DELETE FROM `auto_replies` WHERE `id` = :id AND `chat_id` IS NULL', [':id' => $id]);
            return;
        }
        $this->db->execute('DELETE FROM `auto_replies` WHERE `id` = :id AND `chat_id` = :cid', [':id' => $id, ':cid' => $chatId]);
    }

    public function exportJson(?int $chatId): string
    {
        $triggers = $this->listTriggers($chatId, 200);
        $out = [];
        foreach ($triggers as $tr) {
            $resps = $this->getResponses((int) $tr['id']);
            $out[] = [
                'trigger' => (string) $tr['trigger_text'],
                'match_type' => (string) $tr['match_type'],
                'language_code' => $tr['language_code'],
                'reply_mode' => (string) $tr['reply_mode'],
                'is_enabled' => ((int) $tr['is_enabled']) === 1,
                'responses' => array_map(static fn(array $r): string => (string) $r['response_text'], $resps),
            ];
        }
        return (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    public function importJson(?int $chatId, string $json, int $addedBy): int
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return 0;
        }
        $imported = 0;
        foreach (array_slice($decoded, 0, 100) as $entry) {
            if (!is_array($entry) || empty($entry['trigger']) || !is_string($entry['trigger'])) {
                continue;
            }
            $lang = isset($entry['language_code']) && in_array($entry['language_code'], ['ar', 'en', 'es', 'zh', 'ru'], true)
                ? (string) $entry['language_code'] : null;
            $rid = $this->addTrigger(
                $chatId,
                $entry['trigger'],
                (string) ($entry['match_type'] ?? 'contains'),
                $lang,
                (string) ($entry['reply_mode'] ?? 'reply'),
                $addedBy
            );
            if ($rid === null) {
                continue;
            }
            $resps = is_array($entry['responses'] ?? null) ? $entry['responses'] : [];
            foreach (array_slice($resps, 0, 20) as $r) {
                if (is_string($r) && trim($r) !== '') {
                    $this->addResponse($rid, $r, $lang);
                }
            }
            $imported++;
        }
        return $imported;
    }

    public function countAll(): int
    {
        return (int) ($this->db->fetchColumn('SELECT COUNT(*) FROM `auto_replies`') ?? 0);
    }
}
