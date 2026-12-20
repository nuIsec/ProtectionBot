<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Environment loader & validator.
 * Uses vlucas/phpdotenv when installed, with a strict zero-dependency fallback parser.
 */
final class Env
{
    private static bool $loaded = false;

    /** @var array<string, string> */
    private static array $values = [];

    public static function load(string $basePath): void
    {
        if (self::$loaded) {
            return;
        }

        $envFile = rtrim($basePath, '/\\') . '/.env';

        if (is_file($envFile) && is_readable($envFile)) {
            if (class_exists(\Dotenv\Dotenv::class)) {
                $dotenv = \Dotenv\Dotenv::createImmutable($basePath);
                $dotenv->safeLoad();
            } else {
                self::parseFile($envFile);
            }
        }

        self::$loaded = true;
    }

    private static function parseFile(string $path): void
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = trim(substr($trimmed, 7));
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $pos));
            $value = trim(substr($trimmed, $pos + 1));

            if ($key === '' || !preg_match('/^[A-Z0-9_]+$/i', $key)) {
                continue;
            }

            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                    if ($first === '"') {
                        $value = str_replace(['\\n', '\\r', '\\"', '\\\\'], ["\n", "\r", '"', '\\'], $value);
                    }
                } elseif (str_contains($value, ' #')) {
                    $value = rtrim(explode(' #', $value, 2)[0]);
                }
            }

            if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
            self::$values[$key] = $value;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        if ($val === null) {
            $env = getenv($key);
            $val = $env !== false ? $env : (self::$values[$key] ?? null);
        }

        if ($val === null || $val === '') {
            return $default;
        }

        return (string) $val;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $val = self::get($key);
        if ($val === null) {
            return $default;
        }
        return match (strtolower(trim($val))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => $default,
        };
    }

    public static function int(string $key, int $default = 0): int
    {
        $val = self::get($key);
        if ($val === null || !is_numeric($val)) {
            return $default;
        }
        return (int) $val;
    }

    /**
     * @param list<string> $keys
     */
    public static function require(array $keys): void
    {
        $missing = [];
        foreach ($keys as $key) {
            $val = self::get($key);
            if ($val === null || trim($val) === '') {
                $missing[] = $key;
            }
        }
        if ($missing !== []) {
            throw new RuntimeException(
                'Missing required environment variables in .env: ' . implode(', ', $missing)
            );
        }
    }
}
