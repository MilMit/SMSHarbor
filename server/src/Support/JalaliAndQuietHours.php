<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

final class JalaliAndQuietHours
{
    /**
     * Converts Gregorian (Y, m, d) to Jalali [jy, jm, jd].
     * @return array{0: int, 1: int, 2: int}
     */
    public static function toJalali(int $gy, int $gm, int $gd): array
    {
        $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = 355666 + (365 * $gy) + (int) (($gy2 + 3) / 4) - (int) (($gy2 + 99) / 100) + (int) (($gy2 + 399) / 400) + $gd + $g_d_m[$gm - 1];
        $jy = -1595 + (33 * (int) ($days / 12053));
        $days %= 12053;
        $jy += 4 * (int) ($days / 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += (int) (($days - 1) / 365);
            $days = ($days - 1) % 365;
        }
        $jm = ($days < 186) ? 1 + (int) ($days / 31) : 7 + (int) (($days - 186) / 30);
        $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));
        return [$jy, $jm, $jd];
    }

    public static function formatJalaliNow(string $tzName = 'Asia/Tehran'): string
    {
        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Throwable $e) {
            $tz = new \DateTimeZone('Asia/Tehran');
        }
        $dt = new \DateTimeImmutable('now', $tz);
        [$jy, $jm, $jd] = self::toJalali((int) $dt->format('Y'), (int) $dt->format('n'), (int) $dt->format('j'));
        return sprintf('%04d/%02d/%02d %s', $jy, $jm, $jd, $dt->format('H:i'));
    }

    /**
     * If priority != 'high' and local time in $tzName is in Quiet Hours [22:00..08:00),
     * returns the next 08:00 local time in UTC 'Y-m-d H:i:s'. Otherwise returns null.
     */
    public static function deferIfQuietHours(string $priority, ?\DateTimeImmutable $nowUtc = null, int $quietStartHour = 22, int $quietEndHour = 8, string $tzName = 'Asia/Tehran'): ?string
    {
        if ($priority === 'high') {
            return null;
        }
        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Throwable $e) {
            $tz = new \DateTimeZone('Asia/Tehran');
        }
        $local = ($nowUtc ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone($tz);
        $h = (int) $local->format('G');
        if ($h >= $quietStartHour) {
            $next = $local->modify('+1 day')->setTime($quietEndHour, 0, 0);
            return $next->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        if ($h < $quietEndHour) {
            $next = $local->setTime($quietEndHour, 0, 0);
            return $next->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        return null;
    }
}
