<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

use PDO;

final class ComplianceGuard
{
    private const STOP_KEYWORDS = ['STOP', 'UNSUBSCRIBE', 'CANCEL', 'لغو', 'لغو11', 'لغو ۱۱'];

    public static function isStopKeyword(string $text): bool
    {
        $norm = mb_strtoupper(trim($text), 'UTF-8');
        return in_array($norm, self::STOP_KEYWORDS, true);
    }

    public static function recordSuppression(PDO $pdo, string $tenantId, string $e164, string $reason = 'STOP'): void
    {
        $stmt = $pdo->prepare('REPLACE INTO suppression_lists (id, tenant_id, recipient_e164, reason, created_at) VALUES (:id, :t, :r, :rs, :ca)');
        $stmt->execute([
            ':id' => Uuid::v4(),
            ':t' => $tenantId,
            ':r' => $e164,
            ':rs' => $reason,
            ':ca' => Uuid::nowUtc(),
        ]);
    }
}
