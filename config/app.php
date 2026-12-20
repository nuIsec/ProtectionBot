<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'name' => Env::get('APP_NAME', 'Sentinel AI Guard'),
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG', false),
    'url' => rtrim((string) Env::get('APP_URL', ''), '/'),
    'timezone' => Env::get('TIMEZONE', 'Africa/Cairo'),
    'log_level' => Env::get('LOG_LEVEL', 'warning'),
    'default_language' => Env::get('DEFAULT_LANGUAGE', 'ar'),
    'supported_languages' => ['ar', 'en', 'es', 'zh', 'ru'],
    'app_key' => Env::get('APP_KEY', ''),

    'bot' => [
        'token' => Env::get('BOT_TOKEN', ''),
        'username' => ltrim((string) Env::get('BOT_USERNAME', ''), '@'),
        'super_admin_ids' => array_values(array_filter(array_map(
            static fn(string $id): int => (int) trim($id),
            explode(',', (string) Env::get('SUPER_ADMIN_IDS', ''))
        ), static fn(int $id): bool => $id > 0)),
    ],

    'webhook' => [
        'url' => Env::get('WEBHOOK_URL', ''),
        'secret' => Env::get('WEBHOOK_SECRET', ''),
        'max_connections' => Env::int('WEBHOOK_MAX_CONNECTIONS', 40),
        'drop_pending_updates' => Env::bool('WEBHOOK_DROP_PENDING_UPDATES', false),
        'allowed_updates' => [
            'message',
            'edited_message',
            'callback_query',
            'my_chat_member',
            'chat_member',
            'chat_join_request',
        ],
    ],

    'db' => [
        'host' => Env::get('DB_HOST', 'localhost'),
        'port' => Env::int('DB_PORT', 3306),
        'database' => Env::get('DB_DATABASE', ''),
        'username' => Env::get('DB_USERNAME', ''),
        'password' => Env::get('DB_PASSWORD', ''),
        'charset' => Env::get('DB_CHARSET', 'utf8mb4'),
    ],

    'ai' => [
        'default_provider' => Env::get('AI_DEFAULT_PROVIDER', 'gemini'),
        'request_timeout' => Env::int('AI_REQUEST_TIMEOUT', 15),
        'rate_limit_per_minute' => Env::int('AI_RATE_LIMIT_PER_MINUTE', 20),
        'min_confidence' => (float) Env::get('AI_MIN_CONFIDENCE', '0.75'),
        'providers' => [
            'gemini' => [
                'enabled' => Env::bool('GEMINI_ENABLED', true),
                'label' => 'Google Gemini',
                'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
                'default_model' => '', // Discovered dynamically via /models
            ],
            'groq' => [
                'enabled' => Env::bool('GROQ_ENABLED', true),
                'label' => 'Groq',
                'base_url' => 'https://api.groq.com/openai/v1',
                'default_model' => '', // Discovered dynamically via /models
            ],
            'openrouter' => [
                'enabled' => Env::bool('OPENROUTER_ENABLED', true),
                'label' => 'OpenRouter',
                'base_url' => 'https://openrouter.ai/api/v1',
                'default_model' => '', // Discovered dynamically via /models
            ],
        ],
    ],

    'security' => [
        'url_redirect_check' => Env::bool('URL_REDIRECT_CHECK', false),
        'url_redirect_timeout' => Env::int('URL_REDIRECT_TIMEOUT', 3),
        'cron_secret' => Env::get('CRON_SECRET', ''),
    ],

    'retention' => [
        'log_days' => Env::int('LOG_RETENTION_DAYS', 30),
        'webhook_log_days' => Env::int('WEBHOOK_LOG_RETENTION_DAYS', 7),
    ],
];
