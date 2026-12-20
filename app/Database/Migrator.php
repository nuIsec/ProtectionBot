<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

/**
 * Idempotent database migration runner tracking versions in `schema_migrations`.
 */
final class Migrator
{
    public function __construct(
        private readonly Connection $db,
        private readonly string $migrationsDir
    ) {}

    public function ensureMigrationsTable(): void
    {
        $this->db->execute(
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `version` VARCHAR(120) NOT NULL,
                `batch` INT UNSIGNED NOT NULL DEFAULT 1,
                `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_schema_migrations_version` (`version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
        );
    }

    /**
     * @return array{applied: list<string>, skipped: list<string>}
     */
    public function migrate(): array
    {
        $this->ensureMigrationsTable();

        $files = glob(rtrim($this->migrationsDir, '/\\') . '/*.php');
        if ($files === false) {
            throw new RuntimeException('Unable to read migrations directory: ' . $this->migrationsDir);
        }
        sort($files, SORT_STRING);

        $rows = $this->db->fetchAll('SELECT `version` FROM `schema_migrations`');
        $appliedVersions = array_column($rows, 'version');
        $appliedMap = array_fill_keys($appliedVersions, true);

        $maxBatch = (int) ($this->db->fetchColumn('SELECT COALESCE(MAX(`batch`), 0) FROM `schema_migrations`') ?? 0);
        $nextBatch = $maxBatch + 1;

        $applied = [];
        $skipped = [];

        foreach ($files as $file) {
            $version = basename($file, '.php');
            if (isset($appliedMap[$version])) {
                $skipped[] = $version;
                continue;
            }

            $migration = require $file;
            if (!is_array($migration) || !isset($migration['up']) || !is_callable($migration['up'])) {
                throw new RuntimeException("Invalid migration file format: {$version}");
            }

            // Note: MySQL DDL auto-commits, so statements inside migrations use IF NOT EXISTS for safety.
            ($migration['up'])($this->db);

            $this->db->execute(
                'INSERT INTO `schema_migrations` (`version`, `batch`) VALUES (:version, :batch)',
                [':version' => $version, ':batch' => $nextBatch]
            );
            $applied[] = $version;
        }

        return [
            'applied' => $applied,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function status(): array
    {
        $this->ensureMigrationsTable();
        return $this->db->fetchAll('SELECT `version`, `batch`, `applied_at` FROM `schema_migrations` ORDER BY `id` ASC');
    }
}
