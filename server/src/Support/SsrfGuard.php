<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

final class SsrfGuard
{
    public static function validateWebhookUrl(string $url, bool $allowPrivate = false): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Malformed webhook URL');
        }
        if (strtolower($parts['scheme']) !== 'https') {
            throw new \InvalidArgumentException('Webhook URL must use HTTPS');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal') {
            if (!$allowPrivate) {
                throw new \InvalidArgumentException('Localhost/internal webhook hosts are blocked');
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            self::assertPublicIp($host, $allowPrivate);
            return;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                $ip = $rec['ip'] ?? $rec['ipv6'] ?? null;
                if (is_string($ip)) {
                    self::assertPublicIp($ip, $allowPrivate);
                }
            }
        }
    }

    public static function assertPublicIp(string $ip, bool $allowPrivate = false): void
    {
        if ($allowPrivate) {
            return;
        }
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            throw new \InvalidArgumentException('Webhook resolves to a private, loopback, link-local, or reserved IP');
        }
    }
}
