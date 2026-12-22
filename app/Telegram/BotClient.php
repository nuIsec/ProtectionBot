<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Logging\Logger;
use RuntimeException;

/**
 * Official Telegram Bot API client over cURL with timeouts, retry backoff, and 429 retry_after handling.
 */
final class BotClient
{
    private readonly string $apiBase;

    public function __construct(
        private readonly string $botToken,
        private readonly ?Logger $logger = null,
        private readonly int $timeout = 12
    ) {
        if (trim($botToken) === '') {
            throw new RuntimeException('BOT_TOKEN is missing in .env.');
        }
        $this->apiBase = 'https://api.telegram.org/bot' . $botToken . '/';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function request(string $method, array $params = [], int $maxRetries = 2): array
    {
        $url = $this->apiBase . $method;
        $attempt = 0;

        while (true) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new RuntimeException('Unable to initialize cURL for Telegram API.');
            }

            $payload = json_encode($params, JSON_UNESCAPED_UNICODE);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload === false ? '{}' : $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            $body = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($body === false) {
                if ($attempt < $maxRetries) {
                    $attempt++;
                    usleep(250000 * $attempt);
                    continue;
                }
                $this->logger?->error('Telegram API transport error', ['method' => $method, 'error' => $curlErr]);
                return ['ok' => false, 'error_code' => 0, 'description' => 'Network error: ' . $curlErr];
            }

            $decoded = json_decode((string) $body, true);
            if (!is_array($decoded)) {
                $this->logger?->error('Telegram API invalid JSON', ['method' => $method, 'http_code' => $httpCode]);
                return ['ok' => false, 'error_code' => $httpCode, 'description' => 'Invalid JSON response from Telegram'];
            }

            if (($decoded['ok'] ?? false) === true) {
                return $decoded;
            }

            $errorCode = (int) ($decoded['error_code'] ?? $httpCode);
            $retryAfter = (int) ($decoded['parameters']['retry_after'] ?? 0);

            if ($errorCode === 429 && $retryAfter > 0 && $retryAfter <= 10 && $attempt < $maxRetries) {
                $attempt++;
                sleep($retryAfter);
                continue;
            }

            if ($errorCode >= 500 && $attempt < $maxRetries) {
                $attempt++;
                usleep(300000 * $attempt);
                continue;
            }

            $desc = (string) ($decoded['description'] ?? 'Unknown Telegram error');
            // Ignore benign "message is not modified" noise
            if (!str_contains(strtolower($desc), 'message is not modified')) {
                $this->logger?->warning('Telegram API error', [
                    'method' => $method,
                    'error_code' => $errorCode,
                    'description' => $desc,
                ]);
            }

            return $decoded;
        }
    }

    /** @return array<string, mixed> */
    public function getMe(): array
    {
        return $this->request('getMe');
    }

    /**
     * @param list<string> $allowedUpdates
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, string $secretToken, array $allowedUpdates, int $maxConnections = 40, bool $dropPending = false): array
    {
        return $this->request('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
            'max_connections' => max(1, min(100, $maxConnections)),
            'drop_pending_updates' => $dropPending,
        ]);
    }

    /** @return array<string, mixed> */
    public function deleteWebhook(bool $dropPending = false): array
    {
        return $this->request('deleteWebhook', ['drop_pending_updates' => $dropPending]);
    }

    /** @return array<string, mixed> */
    public function getWebhookInfo(): array
    {
        return $this->request('getWebhookInfo');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sendMessage(int|string $chatId, string $text, array $options = []): array
    {
        $params = array_merge([
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ], $options);
        return $this->request('sendMessage', $params);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sendPhoto(int|string $chatId, string $photoFileId, string $caption = '', array $options = []): array
    {
        return $this->request('sendPhoto', array_merge([
            'chat_id' => $chatId,
            'photo' => $photoFileId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ], $options));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sendVideo(int|string $chatId, string $videoFileId, string $caption = '', array $options = []): array
    {
        return $this->request('sendVideo', array_merge([
            'chat_id' => $chatId,
            'video' => $videoFileId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ], $options));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sendAnimation(int|string $chatId, string $animationFileId, string $caption = '', array $options = []): array
    {
        return $this->request('sendAnimation', array_merge([
            'chat_id' => $chatId,
            'animation' => $animationFileId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ], $options));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sendDocument(int|string $chatId, string $documentFileId, string $caption = '', array $options = []): array
    {
        return $this->request('sendDocument', array_merge([
            'chat_id' => $chatId,
            'document' => $documentFileId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
        ], $options));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sendSticker(int|string $chatId, string $stickerFileId, array $options = []): array
    {
        return $this->request('sendSticker', array_merge([
            'chat_id' => $chatId,
            'sticker' => $stickerFileId,
        ], $options));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function editMessageText(int|string $chatId, int $messageId, string $text, array $options = []): array
    {
        $params = array_merge([
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ], $options);
        return $this->request('editMessageText', $params);
    }

    /** @return array<string, mixed> */
    public function deleteMessage(int|string $chatId, int $messageId): array
    {
        return $this->request('deleteMessage', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ], 1);
    }

    /** @return array<string, mixed> */
    public function answerCallbackQuery(string $callbackQueryId, string $text = '', bool $showAlert = false): array
    {
        return $this->request('answerCallbackQuery', [
            'callback_query_id' => $callbackQueryId,
            'text' => mb_substr($text, 0, 200, 'UTF-8'),
            'show_alert' => $showAlert,
        ], 0);
    }

    /** @return array<string, mixed> */
    public function getChat(int|string $chatId): array
    {
        return $this->request('getChat', ['chat_id' => $chatId]);
    }

    /** @return array<string, mixed> */
    public function getChatMember(int|string $chatId, int $userId): array
    {
        return $this->request('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    /** @return array<string, mixed> */
    public function getChatAdministrators(int|string $chatId): array
    {
        return $this->request('getChatAdministrators', ['chat_id' => $chatId]);
    }

    /** @return array<string, mixed> */
    public function getChatMemberCount(int|string $chatId): array
    {
        return $this->request('getChatMemberCount', ['chat_id' => $chatId]);
    }

    /**
     * @param array<string, bool> $permissions
     * @return array<string, mixed>
     */
    public function restrictChatMember(int|string $chatId, int $userId, array $permissions, int $untilDate = 0): array
    {
        $params = [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'permissions' => $permissions,
            'use_independent_chat_permissions' => true,
        ];
        if ($untilDate > 0) {
            $params['until_date'] = $untilDate;
        }
        return $this->request('restrictChatMember', $params);
    }

    /**
     * @param array<string, bool> $rights
     * @return array<string, mixed>
     */
    public function promoteChatMember(int|string $chatId, int $userId, array $rights): array
    {
        return $this->request('promoteChatMember', array_merge([
            'chat_id' => $chatId,
            'user_id' => $userId,
        ], $rights));
    }

    /** @return array<string, mixed> */
    public function banChatMember(int|string $chatId, int $userId, int $untilDate = 0, bool $revokeMessages = false): array
    {
        $params = [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'revoke_messages' => $revokeMessages,
        ];
        if ($untilDate > 0) {
            $params['until_date'] = $untilDate;
        }
        return $this->request('banChatMember', $params);
    }

    /** @return array<string, mixed> */
    public function unbanChatMember(int|string $chatId, int $userId, bool $onlyIfBanned = true): array
    {
        return $this->request('unbanChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'only_if_banned' => $onlyIfBanned,
        ]);
    }

    /**
     * @param list<array{command: string, description: string}> $commands
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function setMyCommands(array $commands, array $scope = [], string $languageCode = ''): array
    {
        $params = ['commands' => $commands];
        if ($scope !== []) {
            $params['scope'] = $scope;
        }
        if ($languageCode !== '') {
            $params['language_code'] = $languageCode;
        }
        return $this->request('setMyCommands', $params);
    }
}
