<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Routing;

use PDO;

final class RouterEngine
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Selects the best authorized online device & SIM for a tenant without bypassing carrier/quota policies.
     * Supports rule-based routing (priority/source tag -> device/SIM), SIM daily quota enforcement,
     * low-balance deprioritization, and optional Iranian carrier prefix affinity.
     *
     * @return array{device_id: ?string, sim_id: ?string, reason: string}
     */
    public function selectRoute(
        string $tenantId,
        string $recipientE164,
        ?string $preferredDeviceId = null,
        ?string $preferredSimId = null,
        string $priority = 'normal',
        ?string $sourceTag = null
    ): array {
        if ($preferredDeviceId !== null) {
            return ['device_id' => $preferredDeviceId, 'sim_id' => $preferredSimId, 'reason' => 'explicit_device'];
        }

        // Check owner-configured routing rules (routing_rules:<tenantId>)
        $rSt = $this->pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
        $rSt->execute([':k' => 'routing_rules:' . $tenantId]);
        $rulesRaw = $rSt->fetchColumn();
        if (is_string($rulesRaw) && $rulesRaw !== '') {
            $rules = json_decode($rulesRaw, true);
            if (is_array($rules)) {
                foreach ($rules as $rule) {
                    if (!is_array($rule) || empty($rule['device_id'])) continue;
                    $matchKey = (string) ($rule['match'] ?? '');
                    if ($matchKey !== '' && ($matchKey === $priority || ($sourceTag !== null && stripos($sourceTag, $matchKey) !== false))) {
                        $chk = $this->pdo->prepare("SELECT id FROM devices WHERE id = :id AND tenant_id = :t AND status = 'online'");
                        $chk->execute([':id' => $rule['device_id'], ':t' => $tenantId]);
                        if ($chk->fetch()) {
                            return [
                                'device_id' => (string) $rule['device_id'],
                                'sim_id' => !empty($rule['sim_id']) ? (string) $rule['sim_id'] : $preferredSimId,
                                'reason' => "rule:$matchKey",
                            ];
                        }
                    }
                }
            }
        }

        $prefixCarrier = self::detectIranianCarrier($recipientE164);
        $today = gmdate('Y-m-d 00:00:00');
        $stmt = $this->pdo->prepare(
            "SELECT d.id AS device_id, d.priority, s.id AS sim_id, s.app_sim_key, s.carrier_name, s.daily_quota,
                    (SELECT COUNT(*) FROM message_queue mq WHERE mq.target_device_id = d.id AND mq.leased_by_device_id IS NULL) AS q_depth,
                    (SELECT COUNT(*) FROM messages m2 WHERE m2.tenant_id = d.tenant_id AND m2.sim_id = s.id AND m2.direction = 'outbound' AND m2.created_at >= :today) AS sim_used_today
             FROM devices d
             LEFT JOIN sim_cards s ON s.device_id = d.id AND s.is_active = 1
             WHERE d.tenant_id = :t AND d.status = 'online' AND d.profile_scope = 'business'
             ORDER BY d.priority DESC, q_depth ASC"
        );
        $stmt->execute([':t' => $tenantId, ':today' => $today]);
        $candidates = $stmt->fetchAll();

        if (empty($candidates)) {
            return ['device_id' => null, 'sim_id' => null, 'reason' => 'no_online_business_device_queued_for_claim'];
        }

        // Deprioritize SIMs with known low balance (< 5000 Toman) or exceeded daily_quota while keeping fallback
        $balMap = [];
        $bSt = $this->pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'sim_balance:%'");
        if ($bSt) {
            foreach ($bSt->fetchAll() as $br) {
                $dec = json_decode((string) $br['setting_value'], true);
                if (is_array($dec) && isset($dec['amount'])) {
                    $balMap[(string) $br['setting_key']] = (int) $dec['amount'];
                }
            }
        }
        usort($candidates, static function (array $a, array $b) use ($balMap): int {
            $aOver = (!empty($a['daily_quota']) && (int) $a['daily_quota'] > 0 && (int) $a['sim_used_today'] >= (int) $a['daily_quota']) ? 1 : 0;
            $bOver = (!empty($b['daily_quota']) && (int) $b['daily_quota'] > 0 && (int) $b['sim_used_today'] >= (int) $b['daily_quota']) ? 1 : 0;
            if ($aOver !== $bOver) {
                return $aOver <=> $bOver;
            }
            $aKey = !empty($a['app_sim_key']) ? ('sim_balance:' . $a['device_id'] . ':' . $a['app_sim_key']) : '';
            $bKey = !empty($b['app_sim_key']) ? ('sim_balance:' . $b['device_id'] . ':' . $b['app_sim_key']) : '';
            $aLow = ($aKey !== '' && isset($balMap[$aKey]) && $balMap[$aKey] < 5000) ? 1 : 0;
            $bLow = ($bKey !== '' && isset($balMap[$bKey]) && $balMap[$bKey] < 5000) ? 1 : 0;
            if ($aLow !== $bLow) {
                return $aLow <=> $bLow;
            }
            $pri = ((int) $b['priority']) <=> ((int) $a['priority']);
            return $pri !== 0 ? $pri : (((int) $a['q_depth']) <=> ((int) $b['q_depth']));
        });

        if ($prefixCarrier !== null) {
            foreach ($candidates as $c) {
                $cKey = !empty($c['app_sim_key']) ? ('sim_balance:' . $c['device_id'] . ':' . $c['app_sim_key']) : '';
                $cLow = ($cKey !== '' && isset($balMap[$cKey]) && $balMap[$cKey] < 5000);
                if (!$cLow && !empty($c['carrier_name']) && stripos((string) $c['carrier_name'], $prefixCarrier) !== false) {
                    return [
                        'device_id' => $c['device_id'],
                        'sim_id' => $c['sim_id'],
                        'reason' => "carrier_affinity:$prefixCarrier",
                    ];
                }
            }
        }

        $best = $candidates[0];
        return [
            'device_id' => $best['device_id'],
            'sim_id' => $best['sim_id'],
            'reason' => 'highest_priority_lowest_queue_depth',
        ];
    }

    public static function detectIranianCarrier(string $e164): ?string
    {
        if (preg_match('/^\+989(1\d|9[0-9])\d{7}$/', $e164) === 1) {
            return 'MCI';
        }
        if (preg_match('/^\+989(3\d|0[1-5])\d{7}$/', $e164) === 1) {
            return 'Irancell';
        }
        if (preg_match('/^\+9892[0-2]\d{7}$/', $e164) === 1) {
            return 'Rightel';
        }
        return null;
    }
}
