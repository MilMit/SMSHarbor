<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

use PDO;

final class AutoResponder
{
    /**
     * Matches inbound business SMS against keyword rules and returns a template reply if matched
     * and not in cooldown (prevents auto-reply loops).
     */
    public static function matchReply(PDO $pdo, string $tenantId, string $senderE164, string $inboundBody): ?string
    {
        $norm = mb_strtolower(trim($inboundBody), 'UTF-8');
        $rules = [
            '1' => 'درخواست شما ثبت شد. کارشناسان ما به‌زودی با شما تماس می‌گیرند.',
            'قیمت' => 'برای مشاهده تعرفه به‌روز، به وب‌سایت ما مراجعه کنید.',
            'وضعیت' => 'سفارش شما در حال پردازش است.',
            'ping' => 'SMSHarbor Business Gateway OK',
        ];
        if (!isset($rules[$norm])) {
            return null;
        }
        $bucket = 'autoresp:' . $tenantId . ':' . hash('sha256', $senderE164);
        $cutoff = Uuid::addSecondsUtc(-60);
        $chk = $pdo->prepare('SELECT window_start FROM rate_limits WHERE bucket_key = :k');
        $chk->execute([':k' => $bucket]);
        $row = $chk->fetch();
        if ($row && $row['window_start'] >= $cutoff) {
            return null; // Cooldown active: prevent loop
        }
        $pdo->prepare('REPLACE INTO rate_limits (bucket_key, window_start, hit_count) VALUES (:k, :ws, 1)')
            ->execute([':k' => $bucket, ':ws' => Uuid::nowUtc()]);
        return $rules[$norm];
    }
}
