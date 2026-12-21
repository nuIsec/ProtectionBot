<?php

declare(strict_types=1);

namespace App\Logging;

use App\Database\Connection;
use App\Security\InputSanitizer;

/**
 * Structured logger writing secret-scrubbed JSON lines to storage/logs and audit events to MySQL.
 */
final class Logger
{
    private const LEVELS = [
        'debug' => 10,
        'info' => 20,
        'warning' => 30,
        'error' => 40,
        'critical' => 50,
    ];

    private int $minLevel;

    public function __construct(
        private readonly string $logDir,
        string $level = 'warning',
        private readonly ?Connection $db = null
    ) {
        $this->minLevel = self::LEVELS[strtolower($level)] ?? self::LEVELS['warning'];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $numeric = self::LEVELS[strtolower($level)] ?? self::LEVELS['info'];
        if ($numeric < $this->minLevel) {
            return;
        }

        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0750, true);
        }

        $entry = [
            'ts' => gmdate('c'),
            'level' => strtoupper($level),
            'msg' => InputSanitizer::redactSecrets($message),
            'ctx' => $this->scrubContext($context),
        ];

        $file = rtrim($this->logDir, '/\\') . '/bot-' . gmdate('Y-m-d') . '.log';
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /**
     * @param array<string, mixed> $details
     */
    public function audit(?int $chatId, ?int $actorUserId, string $eventType, array $details = []): void
    {
        if (!$this->db instanceof Connection) {
            return;
        }
        try {
            $safeDetails = $this->scrubContext($details);
            $this->db->execute(
                'INSERT INTO `audit_logs` (`chat_id`, `actor_user_id`, `event_type`, `details_json`) VALUES (:cid, :uid, :evt, :json)',
                [
                    ':cid' => $chatId,
                    ':uid' => $actorUserId,
                    ':evt' => substr($eventType, 0, 64),
                    ':json' => json_encode($safeDetails, JSON_UNESCAPED_UNICODE),
                ]
            );
        } catch (\Throwable) {
            // Never crash main flow due to logging failure
        }
    }

    public function logMessageEvent(int $chatId, ?int $userId, int $messageId, string $messageType, string $actionTaken, ?string $module = null): void
    {
        if (!$this->db instanceof Connection) {
            return;
        }
        try {
            $this->db->execute(
                'INSERT INTO `message_logs` (`chat_id`, `user_id`, `message_id`, `message_type`, `action_taken`, `module`)
                 VALUES (:cid, :uid, :mid, :mtype, :action, :mod)',
                [
                    ':cid' => $chatId,
                    ':uid' => $userId,
                    ':mid' => $messageId,
                    ':mtype' => substr($messageType, 0, 32),
                    ':action' => substr($actionTaken, 0, 48),
                    ':mod' => $module !== null ? substr($module, 0, 48) : null,
                ]
            );
        } catch (\Throwable) {
            // Ignore
        }
    }

    /**
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    private function scrubContext(array $data): array
    {
        $clean = [];
        $blockedKeys = ['api_key', 'apikey', 'token', 'bot_token', 'secret', 'password', 'authorization', 'app_key'];
        foreach ($data as $key => $value) {
            $lk = strtolower((string) $key);
            if (in_array($lk, $blockedKeys, true) || str_contains($lk, 'secret') || str_contains($lk, 'api_key')) {
                $clean[$key] = '[REDACTED]';
                continue;
            }
            if (is_string($value)) {
                $clean[$key] = InputSanitizer::redactSecrets($value);
            } elseif (is_array($value)) {
                $clean[$key] = $this->scrubContext($value);
            } else {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /**
     * Reads recent secret-scrubbed ERROR/WARNING/CRITICAL lines from the latest log file.
     *
     * @return list<array{ts: string, level: string, msg: string}>
     */
    public function readRecentErrors(int $limit = 10): array
    {
        $files = glob(rtrim($this->logDir, '/\\') . '/bot-*.log');
        if (!is_array($files) || $files === []) {
            return [];
        }
        rsort($files);
        $lines = @file($files[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines) || $lines === []) {
            return [];
        }
        $out = [];
        for ($i = count($lines) - 1; $i >= 0 && count($out) < $limit; $i--) {
            $entry = json_decode($lines[$i], true);
            if (!is_array($entry)) {
                continue;
            }
            $lvl = strtoupper((string) ($entry['level'] ?? 'INFO'));
            if (!in_array($lvl, ['ERROR', 'CRITICAL', 'WARNING'], true)) {
                continue;
            }
            $out[] = [
                'ts' => substr((string) ($entry['ts'] ?? ''), 0, 19),
                'level' => $lvl,
                'msg' => mb_substr(InputSanitizer::redactSecrets((string) ($entry['msg'] ?? '')), 0, 140, 'UTF-8'),
            ];
        }
        return $out;
    }
}
