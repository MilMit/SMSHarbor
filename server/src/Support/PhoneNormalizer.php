<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

final class PhoneNormalizer
{
    private const PERSIAN_DIGITS = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    private const ARABIC_DIGITS  = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    private const ASCII_DIGITS   = ['0','1','2','3','4','5','6','7','8','9'];

    public static function normalize(string $raw, string $defaultRegion = 'IR'): string
    {
        $s = str_replace(self::PERSIAN_DIGITS, self::ASCII_DIGITS, $raw);
        $s = str_replace(self::ARABIC_DIGITS, self::ASCII_DIGITS, $s);
        $s = preg_replace('/[\s\-\(\)\.]+/', '', trim($s)) ?? '';

        if (strpos($s, '00') === 0) {
            $s = '+' . substr($s, 2);
        }

        if (strtoupper($defaultRegion) === 'IR') {
            if (preg_match('/^09\d{9}$/', $s) === 1) {
                return '+98' . substr($s, 1);
            }
            if (preg_match('/^9\d{9}$/', $s) === 1) {
                return '+98' . $s;
            }
            if (preg_match('/^989\d{9}$/', $s) === 1) {
                return '+' . $s;
            }
        }

        if (preg_match('/^\+[1-9]\d{6,14}$/', $s) === 1) {
            return $s;
        }

        throw new \InvalidArgumentException('Invalid recipient phone number');
    }

    public static function isShortCodeOrPremium(string $e164): bool
    {
        $digits = ltrim($e164, '+');
        return strlen($digits) < 8;
    }

    /**
     * @return array{encoding: string, segments: int, chars: int}
     */
    public static function estimateSegments(string $text): array
    {
        $isGsm7 = preg_match('/^[\x20-\x7E\r\n@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà]*$/u', $text) === 1;
        $len = mb_strlen($text, 'UTF-8');
        if ($isGsm7) {
            $extCount = preg_match_all('/[\^\{\}\\\[~\]\|€]/u', $text);
            $septets = $len + (is_int($extCount) ? $extCount : 0);
            $segments = $septets <= 160 ? 1 : (int) ceil($septets / 153);
            return ['encoding' => 'GSM-7', 'segments' => max(1, $segments), 'chars' => $len];
        }
        $segments = $len <= 70 ? 1 : (int) ceil($len / 67);
        return ['encoding' => 'UCS-2', 'segments' => max(1, $segments), 'chars' => $len];
    }
}
