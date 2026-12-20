<?php

declare(strict_types=1);

/**
 * Cron-compatible background task runner.
 * Add to crontab (every minute):
 *   * * * * * /usr/bin/php /path/to/bot/cron.php >/dev/null 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: cron.php can only be executed from the command line.\n");
}

$basePath = __DIR__;

require_once $basePath . '/app/Core/Autoloader.php';
\App\Core\Autoloader::register($basePath);

use App\Core\App;

try {
    $app = new App($basePath);
    $result = $app->scheduler->runDueTasks(100);
    echo sprintf(
        "[OK] Processed: %d | Failed: %d | Cleaned: %d\n",
        $result['processed'],
        $result['failed'],
        $result['cleaned']
    );
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "[ERROR] Cron runner failed: " . $e->getMessage() . "\n");
    exit(1);
}
