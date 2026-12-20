<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

final class Totp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $length = 16): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::BASE32_ALPHABET[random_int(0, 31)];
        }
        return $out;
    }

    public static function code(string $base32Secret, ?int $timestamp = null, int $period = 30): string
    {
        $ts = $timestamp ?? time();
        $counter = (int) floor($ts / $period);
        $key = self::base32Decode($base32Secret);
        $binCounter = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $binCounter, $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $truncated = (
            ((ord($hash[$offset]) & 0x7f) << 24) |
            ((ord($hash[$offset + 1]) & 0xff) << 16) |
            ((ord($hash[$offset + 2]) & 0xff) << 8) |
            (ord($hash[$offset + 3]) & 0xff)
        );
        return str_pad((string) ($truncated % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function verify(string $base32Secret, string $code, int $window = 1): bool
    {
        if (!preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        $now = time();
        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(self::code($base32Secret, $now + ($i * 30)), $code)) {
                return true;
            }
        }
        return false;
    }

    private static function base32Decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32) ?? '');
        $bits = '';
        for ($i = 0, $len = strlen($b32); $i < $len; $i++) {
            $val = strpos(self::BASE32_ALPHABET, $b32[$i]);
            if ($val !== false) {
                $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
            }
        }
        $out = '';
        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $out .= chr((int) bindec(substr($bits, $i, 8)));
        }
        return $out;
    }
}
