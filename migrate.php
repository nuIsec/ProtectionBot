<?php

declare(strict_types=1);

/**
 * CLI Database Migration Runner
 * Usage: php migrate.php [--status]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: migrate.php can only be executed from the command line.\n");
}

$basePath = __DIR__;

require_once $basePath . '/app/Core/Autoloader.php';
\App\Core\Autoloader::register($basePath);

use App\Core\Config;
use App\Core\Env;
use App\Database\Connection;
use App\Database\Migrator;

try {
    Env::load($basePath);
    Env::require(['DB_DATABASE', 'DB_USERNAME']);

    $config = new Config(require $basePath . '/config/app.php');
    date_default_timezone_set((string) $config->get('timezone', 'UTC'));

    $db = Connection::fromConfig($config);
    $migrator = new Migrator($db, $basePath . '/database/migrations');

    $showStatus = in_array('--status', $argv, true);
    if ($showStatus) {
        $rows = $migrator->status();
        echo "Applied migrations (" . count($rows) . "):\n";
        foreach ($rows as $row) {
            echo sprintf("  [batch %d] %s (%s)\n", (int) $row['batch'], (string) $row['version'], (string) $row['applied_at']);
        }
        exit(0);
    }

    echo "Running database migrations...\n";
    $result = $migrator->migrate();

    foreach ($result['applied'] as $version) {
        echo "  [APPLIED] {$version}\n";
    }
    foreach ($result['skipped'] as $version) {
        echo "  [SKIPPED] {$version} (already applied)\n";
    }

    if ($result['applied'] === []) {
        echo "Database is already up to date.\n";
    } else {
        echo "Successfully applied " . count($result['applied']) . " migration(s).\n";
    }

    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "[ERROR] Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
