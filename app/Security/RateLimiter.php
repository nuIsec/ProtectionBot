<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Connection;

/**
 * Database-backed sliding-window rate limiter (works reliably on shared PHP hosting without Redis).
 */
final class RateLimiter
{
    public function __construct(private readonly Connection $db) {}

    public function allow(string $bucketKey, int $maxHits, int $windowSeconds): bool
    {
        $key = substr(hash('sha256', $bucketKey), 0, 48) . ':' . substr(preg_replace('/[^a-zA-Z0-9:_-]/', '', $bucketKey) ?? '', 0, 80);
        $now = time();

        $row = $this->db->fetchOne(
            'SELECT `id`, `hits`, `window_start`, `expires_at` FROM `rate_limits` WHERE `bucket_key` = :k',
            [':k' => $key]
        );

        if ($row === null || (int) $row['expires_at'] <= $now) {
            $this->db->execute(
                'INSERT INTO `rate_limits` (`bucket_key`, `hits`, `window_start`, `expires_at`)
                 VALUES (:k, 1, :ws, :exp)
                 ON DUPLICATE KEY UPDATE `hits` = 1, `window_start` = :ws2, `expires_at` = :exp2',
                [
                    ':k' => $key,
                    ':ws' => $now,
                    ':exp' => $now + max(1, $windowSeconds),
                    ':ws2' => $now,
                    ':exp2' => $now + max(1, $windowSeconds),
                ]
            );
            return true;
        }

        $hits = (int) $row['hits'];
        if ($hits >= $maxHits) {
            return false;
        }

        $this->db->execute(
            'UPDATE `rate_limits` SET `hits` = `hits` + 1 WHERE `id` = :id',
            [':id' => (int) $row['id']]
        );

        return true;
    }

    public function cleanupExpired(): int
    {
        return $this->db->execute('DELETE FROM `rate_limits` WHERE `expires_at` <= :now', [':now' => time()]);
    }
}
