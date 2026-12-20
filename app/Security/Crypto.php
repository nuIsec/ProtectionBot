<?php

declare(strict_types=1);

namespace App\Security;

use RuntimeException;

/**
 * Authenticated symmetric encryption (AES-256-GCM) for sensitive secrets at rest (e.g., user AI API keys).
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    private readonly string $binaryKey;

    public function __construct(string $appKey)
    {
        $trimmed = trim($appKey);
        if ($trimmed === '') {
            throw new RuntimeException('APP_KEY is not configured in .env. Generate one with: php -r "echo \'base64:\'.base64_encode(random_bytes(32)).PHP_EOL;"');
        }

        if (str_starts_with($trimmed, 'base64:')) {
            $decoded = base64_decode(substr($trimmed, 7), true);
            if ($decoded === false || strlen($decoded) < 32) {
                throw new RuntimeException('APP_KEY must decode to at least 32 random bytes.');
            }
            $this->binaryKey = hash('sha256', $decoded, true);
        } elseif (strlen($trimmed) >= 32) {
            $this->binaryKey = hash('sha256', $trimmed, true);
        } else {
            throw new RuntimeException('APP_KEY must be at least 32 characters long or use base64:<encoded-32-bytes>.');
        }
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->binaryKey, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($ciphertext === false || strlen($tag) !== self::TAG_LEN) {
            throw new RuntimeException('Encryption failed.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $payload): string
    {
        if (!str_starts_with($payload, 'v1:')) {
            throw new RuntimeException('Unsupported ciphertext format.');
        }
        $raw = base64_decode(substr($payload, 3), true);
        if ($raw === false || strlen($raw) <= (self::IV_LEN + self::TAG_LEN)) {
            throw new RuntimeException('Corrupted encrypted payload.');
        }

        $iv = substr($raw, 0, self::IV_LEN);
        $tag = substr($raw, self::IV_LEN, self::TAG_LEN);
        $ciphertext = substr($raw, self::IV_LEN + self::TAG_LEN);

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $this->binaryKey, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new RuntimeException('Decryption failed or authentication tag mismatch.');
        }

        return $plaintext;
    }

    public function fingerprint(string $secret): string
    {
        return substr(hash_hmac('sha256', $secret, $this->binaryKey), 0, 24);
    }

    public static function maskSecret(string $secret): string
    {
        $len = strlen($secret);
        if ($len <= 6) {
            return str_repeat('•', max(4, $len));
        }
        return substr($secret, 0, 3) . '••••••' . substr($secret, -4);
    }
}
