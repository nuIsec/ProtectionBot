<?php

declare(strict_types=1);

namespace App\Protection\LinkProtection;

use App\Database\Repositories\GroupRepository;
use App\Database\Repositories\SettingsRepository;
use App\Moderation\ModerationService;
use App\Security\InputSanitizer;

/**
 * Modular Link Protection:
 *  - External website links
 *  - Telegram invitation links (t.me/+..., joinchat)
 *  - Telegram channel & group links
 *  - URL shorteners
 *  - Optional SSRF-safe redirect inspection
 *  - Domain allowlist & blocklist
 *  - User-specific exemptions
 */
final class LinkProtection
{
    private const SHORTENERS = [
        'bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'buff.ly', 'rebrand.ly',
        'cutt.ly', 'rb.gy', 'shorturl.at', 'tiny.cc', 'lnkd.in', 'soo.gd', 's2r.co', 'adf.ly',
    ];

    public function __construct(
        private readonly SettingsRepository $settingsRepo,
        private readonly GroupRepository $groupRepo,
        private readonly ModerationService $moderation,
        private readonly int $redirectTimeout = 3
    ) {}

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $settings
     */
    public function evaluate(int $chatId, array $message, array $settings, string $lang): bool
    {
        if ((int) ($settings['links_enabled'] ?? 0) !== 1) {
            return false;
        }

        $user = $message['from'] ?? [];
        $userId = (int) ($user['id'] ?? 0);
        if ($this->groupRepo->isExempt($chatId, $userId, 'links')) {
            return false;
        }

        $urls = $this->extractUrls($message);
        if ($urls === []) {
            return false;
        }

        $allowRows = $this->settingsRepo->getDomains($chatId, 'allow');
        $allowlist = array_column($allowRows, 'domain');
        $blockRows = $this->settingsRepo->getDomains($chatId, 'block');
        $blocklist = array_column($blockRows, 'domain');

        $violation = null;
        foreach ($urls as $url) {
            $host = $this->extractHost($url);
            if ($host === '') {
                continue;
            }

            // Explicit allowlist takes precedence
            if ($this->matchesDomainList($host, $allowlist)) {
                continue;
            }

            // Explicit blocklist
            if ($this->matchesDomainList($host, $blocklist)) {
                $violation = 'blocked_domain';
                break;
            }

            // Telegram links
            if ($host === 't.me' || $host === 'telegram.me' || $host === 'telegram.dog') {
                $path = (string) (parse_url($this->ensureScheme($url), PHP_URL_PATH) ?? '');
                if (preg_match('#^/(\+|joinchat/)#i', $path)) {
                    if ((int) ($settings['links_block_tg_invite'] ?? 1) === 1) {
                        $violation = 'tg_invite_link';
                        break;
                    }
                } elseif ((int) ($settings['links_block_tg_channel'] ?? 1) === 1 || (int) ($settings['links_block_tg_group'] ?? 1) === 1) {
                    $violation = 'tg_channel_group_link';
                    break;
                }
                continue;
            }

            // URL shorteners
            if (in_array($host, self::SHORTENERS, true)) {
                if ((int) ($settings['links_block_shorteners'] ?? 1) === 1) {
                    $violation = 'url_shortener';
                    break;
                }
                if ((int) ($settings['links_check_redirects'] ?? 0) === 1) {
                    $destHost = $this->inspectRedirectHost($this->ensureScheme($url));
                    if ($destHost !== '' && $this->matchesDomainList($destHost, $blocklist)) {
                        $violation = 'suspicious_redirect';
                        break;
                    }
                }
            }

            // External website links
            if ((int) ($settings['links_block_external'] ?? 1) === 1) {
                $violation = 'external_link';
                break;
            }
        }

        if ($violation === null) {
            return false;
        }

        $msgId = (int) ($message['message_id'] ?? 0);
        $userName = trim((string) ($user['first_name'] ?? ''));

        $this->moderation->deleteMessage($chatId, $msgId, null, 'protection', $userId, 'links');
        $action = (string) ($settings['links_action'] ?? 'delete');
        $muteMinutes = max(1, (int) ($settings['links_mute_minutes'] ?? 30));

        match ($action) {
            'warn' => $this->moderation->warn($chatId, $userId, $userName, null, 'protection', $violation, $msgId, $lang),
            'mute' => $this->moderation->mute($chatId, $userId, $userName, null, 'protection', $violation, $muteMinutes * 60, time(), 'all', $lang),
            'kick' => $this->moderation->kick($chatId, $userId, $userName, null, 'protection', $violation),
            'ban' => $this->moderation->ban($chatId, $userId, $userName, null, 'protection', $violation, 0),
            default => null,
        };

        return true;
    }

    /**
     * @param array<string, mixed> $message
     * @return list<string>
     */
    private function extractUrls(array $message): array
    {
        $urls = [];
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $entities = array_merge(
            is_array($message['entities'] ?? null) ? $message['entities'] : [],
            is_array($message['caption_entities'] ?? null) ? $message['caption_entities'] : []
        );

        foreach ($entities as $ent) {
            if (!is_array($ent)) {
                continue;
            }
            $type = (string) ($ent['type'] ?? '');
            if ($type === 'text_link' && !empty($ent['url'])) {
                $urls[] = (string) $ent['url'];
            } elseif ($type === 'url') {
                $offset = (int) ($ent['offset'] ?? 0);
                $length = (int) ($ent['length'] ?? 0);
                $sub = mb_substr($text, $offset, $length, 'UTF-8');
                if ($sub !== '') {
                    $urls[] = $sub;
                }
            }
        }

        if (preg_match_all('#(?:https?://|www\.)[^\s<>"]+|(?:t\.me|telegram\.me)/[^\s<>"]+#iu', $text, $m)) {
            foreach ($m[0] as $found) {
                $urls[] = $found;
            }
        }

        return array_values(array_unique($urls));
    }

    private function ensureScheme(string $url): string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        return 'https://' . ltrim($url, '/');
    }

    private function extractHost(string $url): string
    {
        $full = $this->ensureScheme($url);
        $host = strtolower((string) (parse_url($full, PHP_URL_HOST) ?? ''));
        return ltrim($host, 'www.');
    }

    /** @param list<string> $list */
    private function matchesDomainList(string $host, array $list): bool
    {
        foreach ($list as $domain) {
            $d = strtolower(trim((string) $domain));
            if ($d === '') {
                continue;
            }
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                return true;
            }
        }
        return false;
    }

    /**
     * SSRF-safe single-hop HEAD redirect inspection (blocks private/loopback/metadata hosts).
     */
    private function inspectRedirectHost(string $url): string
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        if (!InputSanitizer::isSafePublicHost($host)) {
            return '';
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return '';
        }
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => $this->redirectTimeout,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $headers = curl_exec($ch);
        curl_close($ch);

        if (is_string($headers) && preg_match('/^location:\s*(\S+)/im', $headers, $m)) {
            return $this->extractHost(trim($m[1]));
        }
        return '';
    }
}
