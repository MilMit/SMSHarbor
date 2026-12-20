<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Support;

use PDO;

final class CostAndQuota
{
    public static function tenantSegmentCost(PDO $pdo, string $tenantId, int $tariffPerSegment = 1500): array
    {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(segment_count), 0) AS total_segments, COUNT(*) AS total_messages FROM messages WHERE tenant_id = :t AND direction = 'outbound'");
        $stmt->execute([':t' => $tenantId]);
        $row = $stmt->fetch() ?: ['total_segments' => 0, 'total_messages' => 0];
        $segs = (int) $row['total_segments'];
        return [
            'total_messages' => (int) $row['total_messages'],
            'total_segments' => $segs,
            'tariff_per_segment' => $tariffPerSegment,
            'estimated_cost' => $segs * $tariffPerSegment,
        ];
    }

    public static function checkQuotaThreshold(PDO $pdo, string $tenantId, int $dailyLimit = 500): array
    {
        $today = gmdate('Y-m-d 00:00:00');
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(segment_count), 0) AS used FROM messages WHERE tenant_id = :t AND direction = 'outbound' AND created_at >= :today");
        $stmt->execute([':t' => $tenantId, ':today' => $today]);
        $used = (int) ($stmt->fetchColumn() ?: 0);
        $pct = $dailyLimit > 0 ? (int) round(($used / $dailyLimit) * 100) : 0;

        if ($pct >= 80) {
            $pdo->prepare('INSERT INTO notifications (id, tenant_id, severity, title, body_redacted, created_at) VALUES (:id, :t, :sev, :ti, :bd, :ca)')
                ->execute([
                    ':id' => Uuid::v4(),
                    ':t' => $tenantId,
                    ':sev' => $pct >= 100 ? 'critical' : 'warning',
                    ':ti' => "Quota threshold {$pct}% reached",
                    ':bd' => "Used $used of $dailyLimit daily segments.",
                    ':ca' => Uuid::nowUtc(),
                ]);
        }
        return ['used_today' => $used, 'daily_limit' => $dailyLimit, 'percent' => $pct];
    }

    /**
     * Upserts per-SIM balance in system_settings and emits a deduplicated notification + sim.low_balance outbox event.
     */
    public static function recordSimBalance(
        PDO $pdo,
        string $tenantId,
        string $deviceId,
        string $appSimKey,
        int $amount,
        string $currency = 'Toman',
        int $lowThreshold = 5000
    ): void {
        $now = Uuid::nowUtc();
        $balKey = 'sim_balance:' . $deviceId . ':' . $appSimKey;
        $balVal = json_encode([
            'amount' => max(0, $amount),
            'currency' => $currency,
            'updated_at' => $now,
        ], JSON_UNESCAPED_UNICODE);

        $ex = $pdo->prepare('SELECT setting_key FROM system_settings WHERE setting_key = :k');
        $ex->execute([':k' => $balKey]);
        if ($ex->fetch()) {
            $pdo->prepare('UPDATE system_settings SET setting_value = :v, updated_at = :ua WHERE setting_key = :k')
                ->execute([':v' => $balVal, ':ua' => $now, ':k' => $balKey]);
        } else {
            $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :ua)')
                ->execute([':k' => $balKey, ':v' => $balVal, ':ua' => $now]);
        }

        if ($amount < $lowThreshold) {
            $title = "Low SIM Balance: $appSimKey";
            $today = gmdate('Y-m-d 00:00:00');
            $chk = $pdo->prepare('SELECT id FROM notifications WHERE tenant_id = :t AND title = :ti AND created_at >= :today LIMIT 1');
            $chk->execute([':t' => $tenantId, ':ti' => $title, ':today' => $today]);
            if (!$chk->fetch()) {
                $pdo->prepare('INSERT INTO notifications (id, tenant_id, severity, title, body_redacted, created_at) VALUES (:id, :t, :sev, :ti, :bd, :ca)')
                    ->execute([
                        ':id' => Uuid::v4(),
                        ':t' => $tenantId,
                        ':sev' => 'warning',
                        ':ti' => $title,
                        ':bd' => "SIM $appSimKey on device $deviceId balance is $amount $currency (below $lowThreshold).",
                        ':ca' => $now,
                    ]);
                $pdo->prepare('INSERT INTO transactional_outbox (id, tenant_id, event_type, payload_json, created_at) VALUES (:id, :t, :et, :pj, :ca)')
                    ->execute([
                        ':id' => Uuid::v4(),
                        ':t' => $tenantId,
                        ':et' => 'sim.low_balance',
                        ':pj' => json_encode([
                            'device_id' => $deviceId,
                            'app_sim_key' => $appSimKey,
                            'balance_amount' => $amount,
                            'currency' => $currency,
                            'threshold' => $lowThreshold,
                        ], JSON_UNESCAPED_UNICODE),
                        ':ca' => $now,
                    ]);
            }
        }
    }

    /**
     * Parses Iranian carrier balance SMS (e.g. Irancell 141, MCI 140, Rightel) into Toman.
     * Returns null when the message is not a carrier balance notification.
     */
    public static function parseCarrierBalanceFromSms(string $sender, string $body): ?int
    {
        $s = strtolower(trim($sender));
        $isCarrierSender = (bool) preg_match('/^(?:\+?98)?(?:140|141|98140|98141)|irancell|mci|hamrah|rightel/i', $s);
        $hasBalanceCue = (bool) preg_match('/(اعتبار|مانده|شارژ|باقیمانده|balance).*(تومان|ریال|toman|rial)|(تومان|ریال|toman|rial)/ui', $body);
        if (!$isCarrierSender && !$hasBalanceCue) {
            return null;
        }
        $norm = strtr($body, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ',' => '', '،' => '',
        ]);
        if (!preg_match('/(\d{2,9})\s*(تومان|ریال|toman|rial)/ui', $norm, $m)) {
            return null;
        }
        $val = (int) $m[1];
        $unit = mb_strtolower($m[2], 'UTF-8');
        if ($unit === 'ریال' || $unit === 'rial') {
            $val = (int) floor($val / 10);
        }
        return max(0, $val);
    }
}
