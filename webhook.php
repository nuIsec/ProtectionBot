<?php

declare(strict_types=1);

/**
 * Dual-mode Telegram Webhook script:
 *  - CLI (`php webhook.php [--force|--info|--delete]`): automatically validates .env,
 *    registers the webhook via setWebhook with secret_token & allowed_updates, and verifies
 *    status via getWebhookInfo. NEVER prints BOT_TOKEN or WEBHOOK_SECRET.
 *  - HTTP (`POST /webhook.php`): strictly verifies X-Telegram-Bot-Api-Secret-Token header,
 *    never allows registering/modifying/deleting webhooks, guarantees update_id idempotency,
 *    and dispatches updates to modular handlers.
 */

$basePath = __DIR__;

require_once $basePath . '/app/Core/Autoloader.php';
\App\Core\Autoloader::register($basePath);

use App\Core\App;
use App\Core\Config;
use App\Core\Env;
use App\Database\Connection;
use App\Languages\Translator;
use App\Telegram\BotClient;
use App\Telegram\CommandRegistry;

// =========================================================================
// CLI MODE: Automatic Webhook Registration / Verification
// =========================================================================
if (PHP_SAPI === 'cli') {
    try {
        Env::load($basePath);
        Env::require(['BOT_TOKEN', 'WEBHOOK_URL', 'WEBHOOK_SECRET']);

        $config = new Config(require $basePath . '/config/app.php');
        $webhookUrl = (string) $config->get('webhook.url', '');
        $secret = (string) $config->get('webhook.secret', '');
        $allowedUpdates = (array) $config->get('webhook.allowed_updates', ['message', 'callback_query', 'my_chat_member', 'chat_member']);
        $maxConnections = (int) $config->get('webhook.max_connections', 40);
        $dropPending = (bool) $config->get('webhook.drop_pending_updates', false);

        if (!str_starts_with($webhookUrl, 'https://')) {
            throw new RuntimeException('WEBHOOK_URL must use HTTPS (Telegram requires HTTPS for webhooks).');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secret)) {
            throw new RuntimeException('WEBHOOK_SECRET must be 1-256 characters using only A-Z, a-z, 0-9, underscore, or hyphen.');
        }

        $client = new BotClient((string) $config->get('bot.token', ''));

        if (in_array('--delete', $argv, true)) {
            $del = $client->deleteWebhook($dropPending);
            echo (($del['ok'] ?? false) === true) ? "[OK] Webhook removed.\n" : "[ERROR] Failed to remove webhook: " . ($del['description'] ?? 'unknown') . "\n";
            exit((($del['ok'] ?? false) === true) ? 0 : 1);
        }

        $infoRes = $client->getWebhookInfo();
        if (($infoRes['ok'] ?? false) !== true) {
            throw new RuntimeException('Failed to contact Telegram API: ' . (string) ($infoRes['description'] ?? 'unknown error'));
        }
        $info = is_array($infoRes['result'] ?? null) ? $infoRes['result'] : [];

        $onlyInfo = in_array('--info', $argv, true);
        $force = in_array('--force', $argv, true);

        if (!$onlyInfo) {
            $currentUrl = (string) ($info['url'] ?? '');
            $currentAllowed = is_array($info['allowed_updates'] ?? null) ? $info['allowed_updates'] : [];
            sort($currentAllowed);
            $sortedTarget = $allowedUpdates;
            sort($sortedTarget);

            if (!$force && $currentUrl === $webhookUrl && $currentAllowed === $sortedTarget) {
                echo "[ACTIVE] Webhook is already correctly configured.\n";
            } else {
                echo "Registering Telegram webhook...\n";
                $setRes = $client->setWebhook($webhookUrl, $secret, $allowedUpdates, $maxConnections, $dropPending);
                if (($setRes['ok'] ?? false) !== true) {
                    throw new RuntimeException('setWebhook failed: ' . (string) ($setRes['description'] ?? 'unknown error'));
                }
                echo "[OK] setWebhook succeeded.\n";
            }

            // Always synchronize scoped, localized Telegram bot commands idempotently
            $defaultLang = (string) $config->get('default_language', 'ar');
            $superAdmins = $config->get('bot.super_admin_ids', []);
            $db = null;
            try {
                if ((string) $config->get('db.database', '') !== '') {
                    $db = Connection::fromConfig($config);
                }
            } catch (\Throwable) {
                $db = null;
            }
            $translator = new Translator($basePath . '/languages', $defaultLang, null);
            $registry = new CommandRegistry($client, $translator, $db, is_array($superAdmins) ? $superAdmins : []);
            $cmdSummary = $registry->registerAll($defaultLang);
            echo sprintf(
                "[OK] Bot commands synced (groups cleared: %s, public locales: %d, admin chats: %d).\n",
                $cmdSummary['groups_cleared'] ? 'yes' : 'no',
                $cmdSummary['public_locales'],
                $cmdSummary['admin_chats']
            );

            $verifyRes = $client->getWebhookInfo();
            $info = is_array($verifyRes['result'] ?? null) ? $verifyRes['result'] : [];
        }

        echo "Webhook Status:\n";
        echo "  URL:             " . (($info['url'] ?? '') !== '' ? (string) $info['url'] : '(not set)') . "\n";
        echo "  Pending updates: " . (int) ($info['pending_update_count'] ?? 0) . "\n";
        echo "  Max connections: " . (int) ($info['max_connections'] ?? 0) . "\n";
        echo "  Allowed updates: " . implode(', ', is_array($info['allowed_updates'] ?? null) ? $info['allowed_updates'] : []) . "\n";
        if (!empty($info['last_error_message'])) {
            echo "  Last error:      " . (string) $info['last_error_message'] . "\n";
        }
        exit(0);
    } catch (\Throwable $e) {
        fwrite(STDERR, "[ERROR] Webhook setup failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}

// =========================================================================
// HTTP MODE: Incoming Telegram Webhook Update Receiver
// =========================================================================
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo '{"ok":false,"error":"Method Not Allowed"}';
    exit;
}

try {
    $app = new App($basePath);

    $receivedSecret = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null;
    if (!$app->webhookAuth->verifySecretHeader(is_string($receivedSecret) ? $receivedSecret : null)) {
        http_response_code(403);
        echo '{"ok":false,"error":"Unauthorized"}';
        exit;
    }

    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || $rawBody === '') {
        http_response_code(400);
        echo '{"ok":false,"error":"Empty payload"}';
        exit;
    }

    $update = json_decode($rawBody, true);
    if (!is_array($update) || !isset($update['update_id'])) {
        http_response_code(400);
        echo '{"ok":false,"error":"Invalid JSON update"}';
        exit;
    }

    // Respond quickly to Telegram when FastCGI is available so updates never time out
    if (function_exists('fastcgi_finish_request')) {
        http_response_code(200);
        echo '{"ok":true}';
        fastcgi_finish_request();
        $app->handleUpdate($update);
        exit;
    }

    $app->handleUpdate($update);
    http_response_code(200);
    echo '{"ok":true}';
} catch (\Throwable $e) {
    http_response_code(500);
    echo '{"ok":false}';
}
