<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Queue;

use PDO;
use SMSHarbor\Server\Support\Crypto;
use SMSHarbor\Server\Support\JalaliAndQuietHours;
use SMSHarbor\Server\Support\PhoneNormalizer;
use SMSHarbor\Server\Support\Uuid;

final class QueueService
{
    private PDO $pdo;
    private string $encKeyB64;
    private int $leaseSeconds;

    public function __construct(PDO $pdo, string $encKeyB64, int $leaseSeconds = 60)
    {
        $this->pdo = $pdo;
        $this->encKeyB64 = $encKeyB64;
        $this->leaseSeconds = $leaseSeconds;
    }

    public function enqueue(string $tenantId, array $input, string $idempotencyKey): array
    {
        $recipient = PhoneNormalizer::normalize((string) ($input['recipient'] ?? ''));
        if (PhoneNormalizer::isShortCodeOrPremium($recipient)) {
            throw new \InvalidArgumentException('Short-code or premium destinations are blocked by default policy');
        }
        $body = (string) ($input['body'] ?? '');
        if ($body === '' || mb_strlen($body, 'UTF-8') > 2000) {
            throw new \InvalidArgumentException('Message body must be 1..2000 characters');
        }

        // Check suppression list
        $sup = $this->pdo->prepare('SELECT id FROM suppression_lists WHERE tenant_id = :t AND recipient_e164 = :r');
        $sup->execute([':t' => $tenantId, ':r' => $recipient]);
        if ($sup->fetch()) {
            throw new \DomainException('Recipient is on suppression list');
        }

        $canonical = json_encode([
            'recipient' => $recipient,
            'body' => $body,
            'transport' => 'sms',
            'device_id' => $input['device_id'] ?? null,
            'sim_id' => $input['sim_id'] ?? null,
            'priority' => $input['priority'] ?? 'normal',
            'scheduled_at' => $input['scheduled_at'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $payloadHash = hash('sha256', (string) $canonical);

        // Idempotency check
        $idemStmt = $this->pdo->prepare('SELECT payload_sha256, response_status, response_body FROM idempotency_records WHERE tenant_id = :t AND idempotency_key = :k');
        $idemStmt->execute([':t' => $tenantId, ':k' => $idempotencyKey]);
        if ($row = $idemStmt->fetch()) {
            if (!hash_equals($row['payload_sha256'], $payloadHash)) {
                return ['conflict' => true, 'status' => 409, 'body' => ['error' => ['code' => 'IDEMPOTENCY_CONFLICT', 'message' => 'Idempotency key reused with different payload']]];
            }
            return ['conflict' => false, 'status' => (int) $row['response_status'], 'body' => json_decode($row['response_body'], true)];
        }

        $seg = PhoneNormalizer::estimateSegments($body);
        $now = Uuid::nowUtc();
        $ttl = max(30, min(604800, (int) ($input['ttl_seconds'] ?? 86400)));
        $expiresAt = Uuid::addSecondsUtc($ttl);
        $rawPriority = $input['priority'] ?? 'normal';
        $priority = in_array($rawPriority, ['high', 'normal', 'low'], true) ? $rawPriority : 'normal';
        $scheduledAt = !empty($input['scheduled_at']) ? (string) $input['scheduled_at'] : null;
        if ($scheduledAt === null && !empty($input['respect_quiet_hours'])) {
            $tzName = !empty($input['timezone']) ? (string) $input['timezone'] : 'Asia/Tehran';
            $scheduledAt = JalaliAndQuietHours::deferIfQuietHours($priority, null, 22, 8, $tzName);
        }
        $initialState = $scheduledAt !== null ? 'SCHEDULED' : 'QUEUED';
        $weight = $priority === 'high' ? 100 : ($priority === 'low' ? 10 : 50);

        $msgId = Uuid::v4();
        $bodyEnc = Crypto::encrypt($body, $this->encKeyB64);
        $bodyHash = hash('sha256', $body);
        $targetDevId = !empty($input['device_id']) ? (string) $input['device_id'] : null;
        $targetSimId = !empty($input['sim_id']) ? (string) $input['sim_id'] : null;
        $clientRef = !empty($input['client_reference']) ? (string) $input['client_reference'] : null;
        if ($targetDevId === null) {
            $route = (new \SMSHarbor\Server\Routing\RouterEngine($this->pdo))->selectRoute($tenantId, $recipient, null, $targetSimId, $priority, $clientRef);
            if ($route['device_id'] !== null && strpos($route['reason'], 'rule:') === 0) {
                $targetDevId = $route['device_id'];
                if ($targetSimId === null && $route['sim_id'] !== null) {
                    $targetSimId = $route['sim_id'];
                }
            }
        }

        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO messages (id, tenant_id, direction, profile_scope, recipient_e164, body_enc, body_sha256, encoding, segment_count, transport, state, device_id, sim_id, client_reference, priority, expires_at, scheduled_at, created_at, updated_at)
                 VALUES (:id, :t, :dir, :scope, :rec, :benc, :bhash, :enc, :seg, :tr, :st, :dev, :sim, :cref, :pri, :exp, :sch, :ca, :ua)'
            );
            $ins->execute([
                ':id' => $msgId,
                ':t' => $tenantId,
                ':dir' => 'outbound',
                ':scope' => 'business',
                ':rec' => $recipient,
                ':benc' => $bodyEnc,
                ':bhash' => $bodyHash,
                ':enc' => $seg['encoding'],
                ':seg' => $seg['segments'],
                ':tr' => 'sms',
                ':st' => $initialState,
                ':dev' => $targetDevId,
                ':sim' => $targetSimId,
                ':cref' => $clientRef,
                ':pri' => $priority,
                ':exp' => $expiresAt,
                ':sch' => $scheduledAt,
                ':ca' => $now,
                ':ua' => $now,
            ]);

            $qIns = $this->pdo->prepare(
                'INSERT INTO message_queue (id, message_id, tenant_id, target_device_id, target_sim_id, priority_weight, available_at)
                 VALUES (:id, :mid, :t, :dev, :sim, :w, :av)'
            );
            $qIns->execute([
                ':id' => Uuid::v4(),
                ':mid' => $msgId,
                ':t' => $tenantId,
                ':dev' => $targetDevId,
                ':sim' => $targetSimId,
                ':w' => $weight,
                ':av' => $scheduledAt ?? $now,
            ]);

            $this->recordEvent($msgId, $tenantId, 'client', null, $initialState, null, ['segments' => $seg['segments']]);
            $this->enqueueOutbox($tenantId, 'sms.queued', ['message_id' => $msgId, 'state' => $initialState]);

            $respBody = [
                'id' => $msgId,
                'state' => $initialState,
                'recipient' => $recipient,
                'encoding' => $seg['encoding'],
                'segments' => $seg['segments'],
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ];

            $idemIns = $this->pdo->prepare(
                'INSERT INTO idempotency_records (id, tenant_id, idempotency_key, payload_sha256, response_status, response_body, expires_at)
                 VALUES (:id, :t, :k, :h, :st, :rb, :exp)'
            );
            $idemIns->execute([
                ':id' => Uuid::v4(),
                ':t' => $tenantId,
                ':k' => $idempotencyKey,
                ':h' => $payloadHash,
                ':st' => 202,
                ':rb' => json_encode($respBody, JSON_UNESCAPED_UNICODE),
                ':exp' => Uuid::addSecondsUtc(86400),
            ]);

            $this->pdo->commit();
            return ['conflict' => false, 'status' => 202, 'body' => $respBody];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function claimJobs(string $tenantId, string $deviceId, int $limit = 5): array
    {
        $now = Uuid::nowUtc();
        $leaseExp = Uuid::addSecondsUtc($this->leaseSeconds);
        $limit = max(1, min(20, $limit));

        $this->pdo->beginTransaction();
        try {
            // Expire stale un-acked leases -> QUEUED; acked expired leases -> UNKNOWN
            $this->reapExpiredLeases($tenantId, $now);

            $sel = $this->pdo->prepare(
                "SELECT q.id AS queue_id, q.message_id, q.lease_generation, m.recipient_e164, m.body_enc, m.sim_id, m.expires_at, m.state
                 FROM message_queue q
                 JOIN messages m ON m.id = q.message_id
                 WHERE q.tenant_id = :t
                   AND m.state IN ('QUEUED', 'SCHEDULED', 'RETRY_PENDING')
                   AND q.available_at <= :now1
                   AND m.expires_at > :now2
                   AND q.leased_by_device_id IS NULL
                   AND (q.target_device_id IS NULL OR q.target_device_id = :dev)
                 ORDER BY q.priority_weight DESC, q.available_at ASC
                 LIMIT $limit"
            );
            $sel->execute([':t' => $tenantId, ':now1' => $now, ':now2' => $now, ':dev' => $deviceId]);
            $rows = $sel->fetchAll();

            $claimed = [];
            foreach ($rows as $row) {
                $newGen = (int) $row['lease_generation'] + 1;
                $leaseToken = bin2hex(random_bytes(16));
                $upd = $this->pdo->prepare(
                    'UPDATE message_queue
                     SET leased_by_device_id = :dev, lease_token = :tok, lease_generation = :gen, lease_expires_at = :exp, acked_at = NULL, attempt_count = attempt_count + 1
                     WHERE id = :qid AND leased_by_device_id IS NULL'
                );
                $upd->execute([
                    ':dev' => $deviceId,
                    ':tok' => $leaseToken,
                    ':gen' => $newGen,
                    ':exp' => $leaseExp,
                    ':qid' => $row['queue_id'],
                ]);
                if ($upd->rowCount() === 1) {
                    $this->pdo->prepare('UPDATE messages SET state = :st, device_id = :dev, updated_at = :ua WHERE id = :mid')
                        ->execute([':st' => 'LEASED', ':dev' => $deviceId, ':ua' => $now, ':mid' => $row['message_id']]);
                    $this->recordEvent($row['message_id'], $tenantId, 'server', $row['state'], 'LEASED', $newGen, ['device_id' => $deviceId]);
                    $claimed[] = [
                        'job_id' => $row['message_id'],
                        'lease_token' => $leaseToken,
                        'lease_generation' => $newGen,
                        'lease_expires_at' => $leaseExp,
                        'recipient' => $row['recipient_e164'],
                        'body' => Crypto::decrypt($row['body_enc'], $this->encKeyB64),
                        'sim_id' => $row['sim_id'],
                        'expires_at' => $row['expires_at'],
                    ];
                }
            }
            $this->pdo->commit();
            return $claimed;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function ackJob(string $tenantId, string $deviceId, string $messageId, string $leaseToken, int $generation): void
    {
        $now = Uuid::nowUtc();
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT q.id, q.lease_token, q.lease_generation, q.lease_expires_at, m.state
                 FROM message_queue q JOIN messages m ON m.id = q.message_id
                 WHERE q.message_id = :mid AND q.tenant_id = :t AND q.leased_by_device_id = :dev'
            );
            $stmt->execute([':mid' => $messageId, ':t' => $tenantId, ':dev' => $deviceId]);
            $row = $stmt->fetch();
            if (!$row || !hash_equals((string) $row['lease_token'], $leaseToken) || (int) $row['lease_generation'] !== $generation) {
                throw new \DomainException('Stale or invalid lease fencing token');
            }
            StateMachine::assertTransition($row['state'], 'ACCEPTED_BY_DEVICE', 'device');
            $this->pdo->prepare('UPDATE message_queue SET acked_at = :now WHERE id = :qid')->execute([':now' => $now, ':qid' => $row['id']]);
            $this->pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :mid')->execute([':st' => 'ACCEPTED_BY_DEVICE', ':now' => $now, ':mid' => $messageId]);
            $this->recordEvent($messageId, $tenantId, 'device', $row['state'], 'ACCEPTED_BY_DEVICE', $generation, ['device_id' => $deviceId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function reportEvent(string $tenantId, string $deviceId, string $messageId, string $toState, ?int $generation, array $meta = []): void
    {
        $now = Uuid::nowUtc();
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT state FROM messages WHERE id = :mid AND tenant_id = :t');
            $stmt->execute([':mid' => $messageId, ':t' => $tenantId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new \DomainException('Message not found');
            }
            $fromState = $row['state'];
            if ($fromState === $toState) {
                $this->pdo->commit();
                return; // Idempotent duplicate event
            }
            StateMachine::assertTransition($fromState, $toState, 'device');

            $this->pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :mid')
                ->execute([':st' => $toState, ':now' => $now, ':mid' => $messageId]);
            if (in_array($toState, ['SENT', 'DELIVERED', 'PARTIALLY_SENT', 'FAILED'], true)) {
                $this->pdo->prepare('DELETE FROM message_queue WHERE message_id = :mid')->execute([':mid' => $messageId]);
            }
            if ($toState === 'SENT') {
                $this->deductSimCredit($tenantId, $messageId, $now);
            }
            $this->recordEvent($messageId, $tenantId, 'device', $fromState, $toState, $generation, $meta);

            $eventType = 'sms.' . strtolower($toState);
            $this->enqueueOutbox($tenantId, $eventType, ['message_id' => $messageId, 'state' => $toState, 'meta' => $meta]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function cancelMessage(string $tenantId, string $messageId, string $actor = 'client'): void
    {
        $now = Uuid::nowUtc();
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT state FROM messages WHERE id = :mid AND tenant_id = :t');
            $stmt->execute([':mid' => $messageId, ':t' => $tenantId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new \DomainException('Message not found');
            }
            StateMachine::assertTransition($row['state'], 'CANCELLED', $actor);
            $this->pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :mid')
                ->execute([':st' => 'CANCELLED', ':now' => $now, ':mid' => $messageId]);
            $this->pdo->prepare('DELETE FROM message_queue WHERE message_id = :mid')->execute([':mid' => $messageId]);
            $this->recordEvent($messageId, $tenantId, $actor, $row['state'], 'CANCELLED', null);
            $this->enqueueOutbox($tenantId, 'sms.cancelled', ['message_id' => $messageId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function safeRetry(string $tenantId, string $messageId): void
    {
        $now = Uuid::nowUtc();
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT state, device_id, sim_id FROM messages WHERE id = :mid AND tenant_id = :t');
            $stmt->execute([':mid' => $messageId, ':t' => $tenantId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new \DomainException('Message not found');
            }
            if ($row['state'] !== 'FAILED') {
                throw new \DomainException("Safe retry forbidden from state {$row['state']}; resolve UNKNOWN/PARTIALLY_SENT manually");
            }
            StateMachine::assertTransition('FAILED', 'QUEUED', 'operator');
            $this->pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :mid')
                ->execute([':st' => 'QUEUED', ':now' => $now, ':mid' => $messageId]);
            $this->pdo->prepare('UPDATE message_queue SET leased_by_device_id = NULL, lease_token = NULL, lease_expires_at = NULL, acked_at = NULL, available_at = :now WHERE message_id = :mid')
                ->execute([':now' => $now, ':mid' => $messageId]);
            $this->recordEvent($messageId, $tenantId, 'operator', 'FAILED', 'QUEUED', null);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function releaseScheduledNow(string $tenantId, string $messageId, string $actor = 'operator'): void
    {
        $now = Uuid::nowUtc();
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT state, device_id, priority FROM messages WHERE id = :id AND tenant_id = :t');
            $st->execute([':id' => $messageId, ':t' => $tenantId]);
            $row = $st->fetch();
            if (!$row || $row['state'] !== 'SCHEDULED') {
                throw new \DomainException('Scheduled message not found');
            }
            StateMachine::assertTransition('SCHEDULED', 'QUEUED', $actor);
            $this->pdo->prepare('UPDATE messages SET state = :st, scheduled_at = NULL, updated_at = :now WHERE id = :mid')
                ->execute([':st' => 'QUEUED', ':now' => $now, ':mid' => $messageId]);
            $updQ = $this->pdo->prepare('UPDATE message_queue SET available_at = :av WHERE message_id = :mid');
            $updQ->execute([':av' => $now, ':mid' => $messageId]);
            if ($updQ->rowCount() === 0) {
                $weight = $row['priority'] === 'high' ? 100 : ($row['priority'] === 'low' ? 10 : 50);
                $this->pdo->prepare(
                    'INSERT INTO message_queue (id, message_id, tenant_id, target_device_id, priority_weight, available_at)
                     VALUES (:id, :mid, :t, :dev, :pw, :av)'
                )->execute([
                    ':id' => Uuid::v4(),
                    ':mid' => $messageId,
                    ':t' => $tenantId,
                    ':dev' => $row['device_id'] ?: null,
                    ':pw' => $weight,
                    ':av' => $now,
                ]);
            }
            $this->recordEvent($messageId, $tenantId, $actor, 'SCHEDULED', 'QUEUED', null, ['reason' => 'manual_send_now']);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Pseudo-cron helper: releases due SCHEDULED messages into QUEUED without requiring external OS cron.
     */
    public function releaseDueScheduled(string $tenantId, int $limit = 25): int
    {
        $now = Uuid::nowUtc();
        $st = $this->pdo->prepare(
            "SELECT id, device_id, priority FROM messages
             WHERE tenant_id = :t AND state = 'SCHEDULED' AND scheduled_at IS NOT NULL AND scheduled_at <= :now
             ORDER BY scheduled_at ASC LIMIT :lim"
        );
        $st->bindValue(':t', $tenantId);
        $st->bindValue(':now', $now);
        $st->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $st->execute();
        $released = 0;
        foreach ($st->fetchAll() as $row) {
            try {
                $this->releaseScheduledNow($tenantId, (string) $row['id'], 'server');
                $released++;
            } catch (\Throwable $e) {
                // Ignore individual race/transition errors
            }
        }
        return $released;
    }

    /**
     * Bounded retention cleanup (throttled to once every 6 hours per tenant when $force is false).
     * Removes expired pairing tokens, old idempotency records, old webhook deliveries, and old logs.
     */
    public function runRetentionCleanup(string $tenantId, int $logDays = 90, bool $force = false): array
    {
        $now = Uuid::nowUtc();
        $lastKey = 'retention_last_run:' . $tenantId;
        if (!$force) {
            $st = $this->pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
            $st->execute([':k' => $lastKey]);
            $last = $st->fetchColumn();
            if (is_string($last) && strtotime($last . ' UTC') > (time() - 21600)) {
                return ['skipped' => true];
            }
        }

        $cutoff30 = gmdate('Y-m-d H:i:s', time() - (30 * 86400));
        $cutoffLogs = gmdate('Y-m-d H:i:s', time() - (max(7, $logDays) * 86400));

        $d1 = $this->pdo->prepare('DELETE FROM pairing_tokens WHERE tenant_id = :t AND expires_at < :now');
        $d1->execute([':t' => $tenantId, ':now' => $now]);

        $d2 = $this->pdo->prepare('DELETE FROM idempotency_records WHERE tenant_id = :t AND expires_at < :now');
        $d2->execute([':t' => $tenantId, ':now' => $now]);

        $d3 = $this->pdo->prepare('DELETE FROM message_events WHERE tenant_id = :t AND created_at < :cut');
        $d3->execute([':t' => $tenantId, ':cut' => $cutoffLogs]);

        $d4 = $this->pdo->prepare('DELETE FROM notifications WHERE tenant_id = :t AND created_at < :cut');
        $d4->execute([':t' => $tenantId, ':cut' => $cutoff30]);

        $d5 = $this->pdo->prepare('DELETE FROM webhook_deliveries WHERE webhook_id IN (SELECT id FROM webhooks WHERE tenant_id = :t) AND created_at < :cut');
        $d5->execute([':t' => $tenantId, ':cut' => $cutoff30]);

        $ex = $this->pdo->prepare('SELECT setting_key FROM system_settings WHERE setting_key = :k');
        $ex->execute([':k' => $lastKey]);
        if ($ex->fetch()) {
            $this->pdo->prepare('UPDATE system_settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k')
                ->execute([':v' => $now, ':u' => $now, ':k' => $lastKey]);
        } else {
            $this->pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :u)')
                ->execute([':k' => $lastKey, ':v' => $now, ':u' => $now]);
        }

        return [
            'skipped' => false,
            'pairing_tokens' => $d1->rowCount(),
            'idempotency_records' => $d2->rowCount(),
            'message_events' => $d3->rowCount(),
            'notifications' => $d4->rowCount(),
            'webhook_deliveries' => $d5->rowCount(),
        ];
    }

    private function deductSimCredit(string $tenantId, string $messageId, string $now, int $tariffPerSegment = 1500): void
    {
        $balKey = 'tenant_sim_credit:' . $tenantId;
        $st = $this->pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
        $st->execute([':k' => $balKey]);
        $cur = $st->fetchColumn();
        if ($cur === false) {
            return;
        }
        $segSt = $this->pdo->prepare('SELECT segment_count FROM messages WHERE id = :id');
        $segSt->execute([':id' => $messageId]);
        $segs = max(1, (int) ($segSt->fetchColumn() ?: 1));
        $newBal = max(0, (int) $cur - ($segs * $tariffPerSegment));
        $this->pdo->prepare('REPLACE INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :ua)')
            ->execute([':k' => $balKey, ':v' => (string) $newBal, ':ua' => $now]);
    }

    private function reapExpiredLeases(string $tenantId, string $now): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT q.id AS queue_id, q.message_id, q.lease_generation, q.acked_at, m.state
             FROM message_queue q JOIN messages m ON m.id = q.message_id
             WHERE q.tenant_id = :t
               AND m.state IN ('LEASED', 'ACCEPTED_BY_DEVICE', 'SENDING')
               AND q.leased_by_device_id IS NOT NULL
               AND q.lease_expires_at < :now"
        );
        $stmt->execute([':t' => $tenantId, ':now' => $now]);
        foreach ($stmt->fetchAll() as $row) {
            if ($row['acked_at'] === null) {
                // Lease expired before device ACK -> safe to return to QUEUED
                $this->pdo->prepare('UPDATE message_queue SET leased_by_device_id = NULL, lease_token = NULL, lease_expires_at = NULL WHERE id = :qid')
                    ->execute([':qid' => $row['queue_id']]);
                $this->pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :mid')
                    ->execute([':st' => 'QUEUED', ':now' => $now, ':mid' => $row['message_id']]);
                $this->recordEvent($row['message_id'], $tenantId, 'server', $row['state'], 'QUEUED', (int) $row['lease_generation'], ['reason' => 'lease_expired_before_ack']);
            } else {
                // Acked lease expired -> UNKNOWN, never auto-retry!
                $this->pdo->prepare('UPDATE message_queue SET leased_by_device_id = NULL, lease_token = NULL, lease_expires_at = NULL WHERE id = :qid')
                    ->execute([':qid' => $row['queue_id']]);
                $this->pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :mid')
                    ->execute([':st' => 'UNKNOWN', ':now' => $now, ':mid' => $row['message_id']]);
                $this->recordEvent($row['message_id'], $tenantId, 'server', $row['state'], 'UNKNOWN', (int) $row['lease_generation'], ['reason' => 'lease_expired_after_ack']);
                $this->enqueueOutbox($tenantId, 'sms.unknown', ['message_id' => $row['message_id']]);
            }
        }
    }

    private function recordEvent(string $msgId, string $tenantId, string $actor, ?string $from, string $to, ?int $gen, array $meta = []): void
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO message_events (id, message_id, tenant_id, actor, from_state, to_state, attempt_generation, metadata_json, created_at)
             VALUES (:id, :mid, :t, :act, :fr, :to, :gen, :meta, :ca)'
        );
        $ins->execute([
            ':id' => Uuid::v4(),
            ':mid' => $msgId,
            ':t' => $tenantId,
            ':act' => $actor,
            ':fr' => $from,
            ':to' => $to,
            ':gen' => $gen,
            ':meta' => empty($meta) ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
            ':ca' => Uuid::nowUtc(),
        ]);
    }

    private function enqueueOutbox(string $tenantId, string $eventType, array $payload): void
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO transactional_outbox (id, tenant_id, event_type, payload_json, created_at)
             VALUES (:id, :t, :et, :pj, :ca)'
        );
        $ins->execute([
            ':id' => Uuid::v4(),
            ':t' => $tenantId,
            ':et' => $eventType,
            ':pj' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ':ca' => Uuid::nowUtc(),
        ]);
    }
}
