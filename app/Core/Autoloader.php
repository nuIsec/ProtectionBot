<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Lightweight PSR-4 bootstrap helper for environments with or without Composer autoloader.
 */
final class Autoloader
{
    private static bool $registered = false;

    public static function register(string $basePath): void
    {
        if (self::$registered) {
            return;
        }

        $composerAutoload = rtrim($basePath, '/\\') . '/vendor/autoload.php';
        if (is_file($composerAutoload)) {
            require_once $composerAutoload;
            self::$registered = true;
            return;
        }

        $appPrefix = 'App\\';
        $appDir = rtrim($basePath, '/\\') . '/app/';

        spl_autoload_register(static function (string $class) use ($appPrefix, $appDir): void {
            if (!str_starts_with($class, $appPrefix)) {
                return;
            }
            $relative = substr($class, strlen($appPrefix));
            $file = $appDir . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });

        self::$registered = true;
    }
}
