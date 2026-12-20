<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Webhook;

use PDO;
use SMSHarbor\Server\Support\Crypto;
use SMSHarbor\Server\Support\SsrfGuard;
use SMSHarbor\Server\Support\Uuid;

final class OutboxDispatcher
{
    private PDO $pdo;
    private string $encKeyB64;
    private bool $allowPrivate;

    public function __construct(PDO $pdo, string $encKeyB64, bool $allowPrivate = false)
    {
        $this->pdo = $pdo;
        $this->encKeyB64 = $encKeyB64;
        $this->allowPrivate = $allowPrivate;
    }

    /**
     * Dispatches pending transactional_outbox events to matching active webhooks.
     * @param callable|null $httpPoster Optional test/DI transport: fn(string $url, array $headers, string $body): array{status:int, body:string}
     */
    public function dispatchBatch(int $limit = 20, ?callable $httpPoster = null): int
    {
        $stmt = $this->pdo->prepare('SELECT id, tenant_id, event_type, payload_json FROM transactional_outbox WHERE dispatched_at IS NULL ORDER BY created_at ASC LIMIT :lim');
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $events = $stmt->fetchAll();

        $dispatched = 0;
        foreach ($events as $ev) {
            $whStmt = $this->pdo->prepare('SELECT id, url, events_json, secret_enc, failure_count FROM webhooks WHERE tenant_id = :t AND is_active = 1');
            $whStmt->execute([':t' => $ev['tenant_id']]);
            foreach ($whStmt->fetchAll() as $wh) {
                $subscribed = json_decode((string) $wh['events_json'], true) ?: [];
                if (!in_array($ev['event_type'], $subscribed, true) && !in_array('*', $subscribed, true)) {
                    continue;
                }
                $this->deliverOne($wh, $ev, $httpPoster);
            }
            $this->pdo->prepare('UPDATE transactional_outbox SET dispatched_at = :now WHERE id = :id')
                ->execute([':now' => Uuid::nowUtc(), ':id' => $ev['id']]);
            $dispatched++;
        }
        return $dispatched;
    }

    public function sendTestEvent(string $tenantId, string $webhookId, ?callable $httpPoster = null): array
    {
        $stmt = $this->pdo->prepare('SELECT id, url, events_json, secret_enc, failure_count FROM webhooks WHERE id = :id AND tenant_id = :t');
        $stmt->execute([':id' => $webhookId, ':t' => $tenantId]);
        $wh = $stmt->fetch();
        if (!$wh) {
            throw new \DomainException('Webhook not found');
        }
        $ev = [
            'id' => Uuid::v4(),
            'tenant_id' => $tenantId,
            'event_type' => 'webhook.test',
            'payload_json' => json_encode(['message' => 'SMSHarbor signed webhook test']),
        ];
        $this->deliverOne($wh, $ev, $httpPoster);
        return ['event_id' => $ev['id'], 'webhook_id' => $webhookId];
    }

    public function retryFailedDeliveries(int $limit = 20, ?callable $httpPoster = null): int
    {
        $now = Uuid::nowUtc();
        $stmt = $this->pdo->prepare(
            'SELECT d.id AS del_id, d.event_id, d.event_type, d.attempt_count, w.id AS webhook_id, w.url, w.events_json, w.secret_enc, w.failure_count
             FROM webhook_deliveries d
             JOIN webhooks w ON w.id = d.webhook_id
             WHERE d.delivered_at IS NULL AND d.next_retry_at IS NOT NULL AND d.next_retry_at <= :now AND d.attempt_count < 8 AND w.is_active = 1
             ORDER BY d.next_retry_at ASC LIMIT :lim'
        );
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $retried = 0;
        foreach ($stmt->fetchAll() as $row) {
            $evStmt = $this->pdo->prepare('SELECT id, tenant_id, event_type, payload_json FROM transactional_outbox WHERE id = :id');
            $evStmt->execute([':id' => $row['event_id']]);
            $ev = $evStmt->fetch();
            if ($ev) {
                $this->deliverOne($row, $ev, $httpPoster);
                $retried++;
            }
        }
        return $retried;
    }

    private function deliverOne(array $wh, array $ev, ?callable $httpPoster): void
    {
        $now = Uuid::nowUtc();
        $ts = (string) time();
        $payload = json_encode([
            'event_id' => $ev['id'],
            'event_type' => $ev['event_type'],
            'timestamp_utc' => $now,
            'data' => json_decode((string) $ev['payload_json'], true),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $secret = Crypto::decrypt((string) $wh['secret_enc'], $this->encKeyB64);
        $sig = Crypto::webhookSignature($ts, (string) $payload, $secret);
        $headers = [
            'Content-Type: application/json; charset=utf-8',
            'X-SMSHarbor-Timestamp: ' . $ts,
            'X-SMSHarbor-Signature: ' . $sig,
            'X-SMSHarbor-Event-Id: ' . $ev['id'],
        ];

        $status = 0;
        $respBody = '';
        try {
            SsrfGuard::validateWebhookUrl((string) $wh['url'], $this->allowPrivate);
            if ($httpPoster !== null) {
                $res = $httpPoster((string) $wh['url'], $headers, (string) $payload);
                $status = (int) ($res['status'] ?? 0);
                $respBody = substr((string) ($res['body'] ?? ''), 0, 250);
            } else {
                $ctx = stream_context_create([
                    'http' => [
                        'method' => 'POST',
                        'header' => implode("\r\n", $headers),
                        'content' => $payload,
                        'timeout' => 5,
                        'ignore_errors' => true,
                    ],
                ]);
                $raw = @file_get_contents((string) $wh['url'], false, $ctx);
                $respBody = is_string($raw) ? substr($raw, 0, 250) : 'connection_error';
                $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
            }
        } catch (\Throwable $e) {
            $respBody = 'blocked_or_error: ' . substr($e->getMessage(), 0, 180);
        }

        $ok = $status >= 200 && $status < 300;
        $failures = $ok ? 0 : ((int) $wh['failure_count'] + 1);
        $nextRetry = $ok ? null : Uuid::addSecondsUtc(min(3600, (int) (30 * pow(2, min(7, $failures)))));
        $active = $failures >= 10 ? 0 : 1;

        $this->pdo->prepare('UPDATE webhooks SET failure_count = :fc, is_active = :act WHERE id = :id')
            ->execute([':fc' => $failures, ':act' => $active, ':id' => $wh['id']]);

        $this->pdo->prepare(
            'INSERT INTO webhook_deliveries (id, webhook_id, event_id, event_type, http_status, response_redacted, attempt_count, next_retry_at, delivered_at, created_at)
             VALUES (:id, :wid, :eid, :et, :st, :rr, 1, :nr, :da, :ca)'
        )->execute([
            ':id' => Uuid::v4(),
            ':wid' => $wh['id'],
            ':eid' => $ev['id'],
            ':et' => $ev['event_type'],
            ':st' => $status,
            ':rr' => preg_replace('/[^\x20-\x7E]/', '?', $respBody),
            ':nr' => $nextRetry,
            ':da' => $ok ? $now : null,
            ':ca' => $now,
        ]);
    }
}
