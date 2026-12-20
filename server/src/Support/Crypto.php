<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

final class Crypto
{
    public static function encrypt(string $plaintext, string $keyB64): string
    {
        $key = base64_decode($keyB64, true);
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('Invalid 32-byte encryption key');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $encoded, string $keyB64): string
    {
        if (strncmp($encoded, 'v1:', 3) !== 0) {
            throw new \RuntimeException('Unsupported ciphertext version');
        }
        $key = base64_decode($keyB64, true);
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('Invalid 32-byte encryption key');
        }
        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) < 28) {
            throw new \RuntimeException('Malformed ciphertext');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new \RuntimeException('Decryption failed');
        }
        return $plain;
    }

    public static function canonicalDeviceSignature(
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $rawBody,
        string $secret
    ): string {
        $bodyHash = hash('sha256', $rawBody);
        $canonical = strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . $bodyHash;
        return hash_hmac('sha256', $canonical, $secret);
    }

    public static function verifyHmac(string $expected, string $provided): bool
    {
        return hash_equals(strtolower($expected), strtolower($provided));
    }

    public static function webhookSignature(string $timestamp, string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }
}
