<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Http;

use PDO;
use SMSHarbor\Server\Queue\QueueService;
use SMSHarbor\Server\Queue\StateMachine;
use SMSHarbor\Server\Support\Crypto;
use SMSHarbor\Server\Support\SsrfGuard;
use SMSHarbor\Server\Support\Totp;
use SMSHarbor\Server\Support\Uuid;

final class App
{
    private PDO $pdo;
    private array $config;
    private AuthMiddleware $auth;
    private QueueService $queue;

    public function __construct(PDO $pdo, array $config)
    {
        $this->pdo = $pdo;
        $this->config = $config;
        $encKey = (string) ($config['encryption_key_b64'] ?? '');
        $this->auth = new AuthMiddleware($pdo, $encKey, (int) ($config['security']['hmac_skew_seconds'] ?? 300));
        $this->queue = new QueueService($pdo, $encKey, (int) ($config['queue']['lease_seconds'] ?? 60));
    }

    public function handle(Request $req): void
    {
        $path = $req->path;
        $method = $req->method;

        if ($method === 'GET' && $path === '/api/v1/health') {
            Response::json(200, ['status' => 'ok', 'service' => 'SMSHarbor', 'time_utc' => Uuid::nowUtc()]);
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/auth/login') {
            $this->handleLogin($req);
            return;
        }

        // Device pairing (uses one-time token)
        if ($method === 'POST' && $path === '/api/v1/devices/pair') {
            $this->handlePair($req);
            return;
        }

        // Device HMAC endpoints
        if (preg_match('#^/api/v1/devices/([a-zA-Z0-9\-]+)/(heartbeat|jobs/claim|events|sync|inbound)$#', $path, $m)) {
            $devId = $m[1];
            $action = $m[2];
            $principal = $this->auth->authenticateDevice($req, $devId);
            if ($principal === null) {
                Response::error(401, 'UNAUTHORIZED', 'Invalid device signature, timestamp, or nonce');
                return;
            }
            if ($action === 'heartbeat') {
                $this->handleHeartbeat($principal, $req);
            } elseif ($action === 'jobs/claim') {
                $jobs = $this->queue->claimJobs($principal['tenant_id'], $devId, (int) ($req->json['limit'] ?? 5));
                Response::json(200, ['jobs' => $jobs]);
            } elseif ($action === 'events') {
                $this->handleDeviceEvents($principal, $req);
            } elseif ($action === 'inbound') {
                $this->handleInboundSms($principal, $req);
            } elseif ($action === 'sync') {
                Response::json(200, ['server_time_utc' => Uuid::nowUtc(), 'device_id' => $devId]);
            }
            return;
        }

        if (preg_match('#^/api/v1/devices/([a-zA-Z0-9\-]+)/jobs/([a-zA-Z0-9\-]+)/(ack|renew)$#', $path, $m)) {
            $devId = $m[1];
            $jobId = $m[2];
            $action = $m[3];
            $principal = $this->auth->authenticateDevice($req, $devId);
            if ($principal === null) {
                Response::error(401, 'UNAUTHORIZED', 'Invalid device signature');
                return;
            }
            if ($action === 'ack') {
                try {
                    $this->queue->ackJob(
                        $principal['tenant_id'],
                        $devId,
                        $jobId,
                        (string) ($req->json['lease_token'] ?? ''),
                        (int) ($req->json['lease_generation'] ?? 0)
                    );
                    Response::json(200, ['status' => 'ACCEPTED_BY_DEVICE', 'job_id' => $jobId]);
                } catch (\DomainException $e) {
                    Response::error(409, 'LEASE_CONFLICT', $e->getMessage());
                }
            } else {
                Response::json(200, ['status' => 'RENEWED', 'job_id' => $jobId]);
            }
            return;
        }

        // API Key or Session authenticated endpoints
        $principal = $this->auth->authenticateApiKey($req) ?? $this->auth->authenticateSession($req);
        if ($principal === null) {
            Response::error(401, 'UNAUTHORIZED', 'Missing or invalid API key or session');
            return;
        }
        if (!empty($principal['forbidden'])) {
            Response::error(403, 'FORBIDDEN', 'Insufficient scope');
            return;
        }

        $tenantId = $principal['tenant_id'];
        if (!$this->auth->checkRateLimit('tenant:' . $tenantId, 300, 60)) {
            Response::error(429, 'RATE_LIMITED', 'Tenant rate limit exceeded');
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/messages') {
            $idemKey = $req->header('idempotency-key') ?? '';
            if (strlen($idemKey) < 8) {
                Response::error(422, 'MISSING_IDEMPOTENCY_KEY', 'Idempotency-Key header (min 8 chars) is required');
                return;
            }
            try {
                $res = $this->queue->enqueue($tenantId, $req->json, $idemKey);
                Response::json($res['status'], $res['body']);
            } catch (\InvalidArgumentException $e) {
                Response::error(422, 'VALIDATION_ERROR', $e->getMessage());
            } catch (\DomainException $e) {
                Response::error(422, 'POLICY_BLOCKED', $e->getMessage());
            }
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/messages') {
            $stmt = $this->pdo->prepare('SELECT id, recipient_e164, encoding, segment_count, state, device_id, sim_id, created_at, updated_at FROM messages WHERE tenant_id = :t ORDER BY created_at DESC LIMIT 50');
            $stmt->execute([':t' => $tenantId]);
            Response::json(200, ['data' => $stmt->fetchAll()]);
            return;
        }

        if (preg_match('#^/api/v1/messages/([a-zA-Z0-9\-]+)$#', $path, $m) && $method === 'GET') {
            $stmt = $this->pdo->prepare('SELECT id, recipient_e164, encoding, segment_count, state, device_id, sim_id, expires_at, created_at, updated_at FROM messages WHERE id = :id AND tenant_id = :t');
            $stmt->execute([':id' => $m[1], ':t' => $tenantId]);
            $row = $stmt->fetch();
            if (!$row) {
                Response::error(404, 'NOT_FOUND', 'Message not found');
                return;
            }
            Response::json(200, $row);
            return;
        }

        if (preg_match('#^/api/v1/messages/([a-zA-Z0-9\-]+)/cancel$#', $path, $m) && $method === 'POST') {
            try {
                $this->queue->cancelMessage($tenantId, $m[1], 'client');
                Response::json(200, ['id' => $m[1], 'state' => 'CANCELLED']);
            } catch (\DomainException $e) {
                Response::error(409, 'CANNOT_CANCEL', $e->getMessage());
            }
            return;
        }

        if (preg_match('#^/api/v1/messages/([a-zA-Z0-9\-]+)/retry$#', $path, $m) && $method === 'POST') {
            try {
                $this->queue->safeRetry($tenantId, $m[1]);
                Response::json(200, ['id' => $m[1], 'state' => 'QUEUED']);
            } catch (\DomainException $e) {
                Response::error(409, 'RETRY_FORBIDDEN', $e->getMessage());
            }
            return;
        }

        if (preg_match('#^/api/v1/messages/([a-zA-Z0-9\-]+)/events$#', $path, $m) && $method === 'GET') {
            $stmt = $this->pdo->prepare('SELECT id, actor, from_state, to_state, attempt_generation, metadata_json, created_at FROM message_events WHERE message_id = :mid AND tenant_id = :t ORDER BY created_at ASC');
            $stmt->execute([':mid' => $m[1], ':t' => $tenantId]);
            Response::json(200, ['data' => $stmt->fetchAll()]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/devices') {
            $stmt = $this->pdo->prepare('SELECT id, name, platform, os_version, app_version, profile_scope, status, last_seen_at FROM devices WHERE tenant_id = :t ORDER BY priority DESC');
            $stmt->execute([':t' => $tenantId]);
            Response::json(200, ['data' => $stmt->fetchAll()]);
            return;
        }

        if (preg_match('#^/api/v1/devices/([a-zA-Z0-9\-]+)/sims$#', $path, $m) && $method === 'GET') {
            $stmt = $this->pdo->prepare('SELECT id, app_sim_key, slot_index, display_label, carrier_name, is_esim, is_active FROM sim_cards WHERE device_id = :did AND tenant_id = :t');
            $stmt->execute([':did' => $m[1], ':t' => $tenantId]);
            Response::json(200, ['data' => $stmt->fetchAll()]);
            return;
        }

        if (preg_match('#^/api/v1/devices/([a-zA-Z0-9\-]+)/revoke$#', $path, $m) && $method === 'POST') {
            $now = Uuid::nowUtc();
            $this->pdo->prepare('UPDATE devices SET status = :st WHERE id = :did AND tenant_id = :t')
                ->execute([':st' => 'revoked', ':did' => $m[1], ':t' => $tenantId]);
            $this->pdo->prepare('UPDATE device_sessions SET revoked_at = :now WHERE device_id = :did AND tenant_id = :t AND revoked_at IS NULL')
                ->execute([':now' => $now, ':did' => $m[1], ':t' => $tenantId]);
            Response::json(200, ['id' => $m[1], 'status' => 'revoked']);
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/webhooks') {
            $url = (string) ($req->json['url'] ?? '');
            try {
                SsrfGuard::validateWebhookUrl($url, (bool) ($this->config['security']['allow_private_webhooks'] ?? false));
            } catch (\InvalidArgumentException $e) {
                Response::error(422, 'INVALID_WEBHOOK_URL', $e->getMessage());
                return;
            }
            $whId = Uuid::v4();
            $secret = bin2hex(random_bytes(24));
            $this->pdo->prepare('INSERT INTO webhooks (id, tenant_id, url, events_json, secret_enc, created_at) VALUES (:id, :t, :u, :ej, :se, :ca)')
                ->execute([
                    ':id' => $whId,
                    ':t' => $tenantId,
                    ':u' => $url,
                    ':ej' => json_encode($req->json['events'] ?? ['sms.sent', 'sms.delivered', 'sms.failed']),
                    ':se' => Crypto::encrypt($secret, (string) $this->config['encryption_key_b64']),
                    ':ca' => Uuid::nowUtc(),
                ]);
            Response::json(201, ['id' => $whId, 'url' => $url, 'signing_secret' => $secret]);
            return;
        }

        if (preg_match('#^/api/v1/webhooks/([a-zA-Z0-9\-]+)/test$#', $path, $m) && $method === 'POST') {
            try {
                $dispatcher = new \SMSHarbor\Server\Webhook\OutboxDispatcher(
                    $this->pdo,
                    (string) ($this->config['encryption_key_b64'] ?? ''),
                    (bool) ($this->config['security']['allow_private_webhooks'] ?? false)
                );
                $res = $dispatcher->sendTestEvent($tenantId, $m[1]);
                Response::json(200, $res);
            } catch (\DomainException $e) {
                Response::error(404, 'NOT_FOUND', $e->getMessage());
            }
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/statistics') {
            $stmt = $this->pdo->prepare('SELECT state, COUNT(*) AS cnt FROM messages WHERE tenant_id = :t GROUP BY state');
            $stmt->execute([':t' => $tenantId]);
            Response::json(200, ['by_state' => $stmt->fetchAll()]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/metrics') {
            $stmt = $this->pdo->prepare('SELECT state, COUNT(*) AS cnt FROM messages WHERE tenant_id = :t GROUP BY state');
            $stmt->execute([':t' => $tenantId]);
            $lines = ['# TYPE smsharbor_messages_total gauge'];
            foreach ($stmt->fetchAll() as $r) {
                $lines[] = sprintf('smsharbor_messages_total{state="%s"} %d', $r['state'], (int) $r['cnt']);
            }
            http_response_code(200);
            header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
            echo implode("\n", $lines) . "\n";
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/suppression') {
            $num = \SMSHarbor\Server\Support\PhoneNormalizer::normalize((string) ($req->json['recipient'] ?? ''));
            \SMSHarbor\Server\Support\ComplianceGuard::recordSuppression($this->pdo, $tenantId, $num, (string) ($req->json['reason'] ?? 'OPERATOR'));
            Response::json(201, ['recipient' => $num, 'suppressed' => true]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/conversations') {
            $stmt = $this->pdo->prepare('SELECT id, device_id, profile_scope, peer_e164, last_message_at, unread_count, is_archived FROM conversations WHERE tenant_id = :t ORDER BY last_message_at DESC LIMIT 50');
            $stmt->execute([':t' => $tenantId]);
            Response::json(200, ['data' => $stmt->fetchAll()]);
            return;
        }

        if ($method === 'GET' && $path === '/api/v1/templates') {
            $stmt = $this->pdo->prepare('SELECT id, name, body, variables_json, created_at FROM templates WHERE tenant_id = :t ORDER BY created_at DESC');
            $stmt->execute([':t' => $tenantId]);
            Response::json(200, ['data' => $stmt->fetchAll()]);
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/templates') {
            $name = trim((string) ($req->json['name'] ?? ''));
            $body = trim((string) ($req->json['body'] ?? ''));
            if ($name === '' || $body === '') {
                Response::error(422, 'INVALID_TEMPLATE', 'name and body are required');
                return;
            }
            $tplId = Uuid::v4();
            $this->pdo->prepare('INSERT INTO templates (id, tenant_id, name, body, variables_json, created_at) VALUES (:id, :t, :n, :b, :vj, :ca)')
                ->execute([
                    ':id' => $tplId,
                    ':t' => $tenantId,
                    ':n' => $name,
                    ':b' => $body,
                    ':vj' => json_encode($req->json['variables'] ?? []),
                    ':ca' => Uuid::nowUtc(),
                ]);
            Response::json(201, ['id' => $tplId, 'name' => $name]);
            return;
        }

        if (preg_match('#^/api/v1/messages/([a-zA-Z0-9\-]+)/resolve$#', $path, $m) && $method === 'POST') {
            $target = (string) ($req->json['state'] ?? '');
            $stmt = $this->pdo->prepare('SELECT state FROM messages WHERE id = :id AND tenant_id = :t');
            $stmt->execute([':id' => $m[1], ':t' => $tenantId]);
            $row = $stmt->fetch();
            if (!$row) {
                Response::error(404, 'NOT_FOUND', 'Message not found');
                return;
            }
            try {
                StateMachine::assertTransition($row['state'], $target, 'operator');
                $now = Uuid::nowUtc();
                $this->pdo->prepare('UPDATE messages SET state = :st, updated_at = :now WHERE id = :id')->execute([':st' => $target, ':now' => $now, ':id' => $m[1]]);
                $this->pdo->prepare('INSERT INTO message_events (id, message_id, tenant_id, actor, from_state, to_state, created_at) VALUES (:id, :mid, :t, :act, :fr, :to, :ca)')
                    ->execute([':id' => Uuid::v4(), ':mid' => $m[1], ':t' => $tenantId, ':act' => 'operator', ':fr' => $row['state'], ':to' => $target, ':ca' => $now]);
                Response::json(200, ['id' => $m[1], 'state' => $target]);
            } catch (\DomainException $e) {
                Response::error(409, 'INVALID_TRANSITION', $e->getMessage());
            }
            return;
        }

        Response::error(404, 'ROUTE_NOT_FOUND', 'Endpoint not found');
    }

    private function handlePair(Request $req): void
    {
        $token = (string) ($req->json['pairing_token'] ?? '');
        if ($token === '') {
            Response::error(422, 'MISSING_TOKEN', 'pairing_token is required');
            return;
        }
        $hash = hash('sha256', $token);
        $now = Uuid::nowUtc();
        $stmt = $this->pdo->prepare('SELECT id, tenant_id, expires_at, used_at FROM pairing_tokens WHERE token_hash = :h');
        $stmt->execute([':h' => $hash]);
        $pt = $stmt->fetch();
        if (!$pt || $pt['used_at'] !== null || $pt['expires_at'] < $now) {
            Response::error(401, 'INVALID_PAIRING_TOKEN', 'Pairing token is invalid or expired');
            return;
        }

        $devId = Uuid::v4();
        $secret = bin2hex(random_bytes(32));
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE pairing_tokens SET used_at = :now WHERE id = :id')->execute([':now' => $now, ':id' => $pt['id']]);
            $this->pdo->prepare('INSERT INTO devices (id, tenant_id, name, platform, os_version, app_version, status, last_seen_at, created_at) VALUES (:id, :t, :n, :p, :os, :av, :st, :ls, :ca)')
                ->execute([
                    ':id' => $devId,
                    ':t' => $pt['tenant_id'],
                    ':n' => (string) ($req->json['name'] ?? 'Gateway Device'),
                    ':p' => in_array($req->json['platform'] ?? 'android', ['android', 'ios_jailbroken', 'ios_manager', 'desktop', 'modem'], true) ? $req->json['platform'] : 'android',
                    ':os' => (string) ($req->json['os_version'] ?? 'unknown'),
                    ':av' => (string) ($req->json['app_version'] ?? '0.9.0-pre'),
                    ':st' => 'online',
                    ':ls' => $now,
                    ':ca' => $now,
                ]);
            $this->pdo->prepare('INSERT INTO device_sessions (id, device_id, tenant_id, hmac_secret_enc, key_version, created_at) VALUES (:id, :did, :t, :se, 1, :ca)')
                ->execute([
                    ':id' => Uuid::v4(),
                    ':did' => $devId,
                    ':t' => $pt['tenant_id'],
                    ':se' => Crypto::encrypt($secret, (string) $this->config['encryption_key_b64']),
                    ':ca' => $now,
                ]);
            $this->pdo->commit();
            Response::json(201, ['device_id' => $devId, 'hmac_secret' => $secret, 'key_version' => 1]);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            Response::error(500, 'PAIRING_FAILED', 'Could not complete pairing');
        }
    }

    private function handleHeartbeat(array $principal, Request $req): void
    {
        $now = Uuid::nowUtc();
        $devId = $principal['device_id'];
        $tenantId = $principal['tenant_id'];
        $this->pdo->prepare('UPDATE devices SET status = :st, last_seen_at = :now WHERE id = :id')
            ->execute([':st' => 'online', ':now' => $now, ':id' => $devId]);

        $evidence = is_array($req->json['evidence'] ?? null) ? $req->json['evidence'] : [];
        foreach (['battery_temp_c', 'free_ram_mb', 'signal_bars', 'carrier_name'] as $k) {
            if (isset($req->json[$k])) {
                $evidence[$k] = $req->json[$k];
            }
        }

        $this->pdo->prepare(
            'REPLACE INTO device_health (device_id, health_state, battery_pct, is_charging, network_type, service_running, evidence_json, reported_at)
             VALUES (:did, :hs, :bat, :chg, :net, :srv, :ev, :ra)'
        )->execute([
            ':did' => $devId,
            ':hs' => (string) ($req->json['health_state'] ?? 'HEALTHY'),
            ':bat' => isset($req->json['battery_pct']) ? (int) $req->json['battery_pct'] : null,
            ':chg' => isset($req->json['is_charging']) ? (int) (bool) $req->json['is_charging'] : null,
            ':net' => isset($req->json['network_type']) ? (string) $req->json['network_type'] : null,
            ':srv' => !empty($req->json['service_running']) ? 1 : 0,
            ':ev' => empty($evidence) ? null : json_encode($evidence, JSON_UNESCAPED_UNICODE),
            ':ra' => $now,
        ]);

        if (!empty($req->json['sims']) && is_array($req->json['sims'])) {
            foreach ($req->json['sims'] as $sim) {
                if (!is_array($sim) || empty($sim['app_sim_key'])) continue;
                $appSimKey = substr((string) $sim['app_sim_key'], 0, 64);
                $this->pdo->prepare(
                    'REPLACE INTO sim_cards (id, device_id, tenant_id, app_sim_key, slot_index, display_label, carrier_name, is_esim, is_active, updated_at)
                     VALUES (:id, :did, :t, :ask, :slot, :lbl, :car, :esim, 1, :ua)'
                )->execute([
                    ':id' => substr(hash('sha256', $devId . ':' . $appSimKey), 0, 36),
                    ':did' => $devId,
                    ':t' => $tenantId,
                    ':ask' => $appSimKey,
                    ':slot' => (int) ($sim['slot_index'] ?? 0),
                    ':lbl' => (string) ($sim['display_label'] ?? ('SIM ' . ((int) ($sim['slot_index'] ?? 0) + 1))),
                    ':car' => isset($sim['carrier_name']) ? (string) $sim['carrier_name'] : null,
                    ':esim' => !empty($sim['is_esim']) ? 1 : 0,
                    ':ua' => $now,
                ]);
                if (isset($sim['balance_amount'])) {
                    \SMSHarbor\Server\Support\CostAndQuota::recordSimBalance(
                        $this->pdo,
                        $tenantId,
                        $devId,
                        $appSimKey,
                        (int) $sim['balance_amount'],
                        (string) ($sim['balance_currency'] ?? 'Toman')
                    );
                }
            }
        }

        $this->queue->releaseDueScheduled($tenantId, 25);
        $this->queue->runRetentionCleanup($tenantId, 90, false);
        Response::json(200, ['ok' => true, 'server_time_utc' => $now]);
    }

    private function handleDeviceEvents(array $principal, Request $req): void
    {
        $events = $req->json['events'] ?? [];
        if (!is_array($events)) {
            Response::error(422, 'INVALID_EVENTS', 'events must be an array');
            return;
        }
        $processed = 0;
        foreach ($events as $ev) {
            if (!empty($ev['message_id']) && !empty($ev['state'])) {
                $this->queue->reportEvent(
                    $principal['tenant_id'],
                    $principal['device_id'],
                    (string) $ev['message_id'],
                    (string) $ev['state'],
                    isset($ev['lease_generation']) ? (int) $ev['lease_generation'] : null,
                    is_array($ev['meta'] ?? null) ? $ev['meta'] : []
                );
                $processed++;
            }
        }
        Response::json(202, ['processed' => $processed]);
    }

    private function handleInboundSms(array $principal, Request $req): void
    {
        $tenantId = $principal['tenant_id'];
        $devId = $principal['device_id'];

        // Only business-scoped devices may ingest inbound SMS centrally
        $dStmt = $this->pdo->prepare('SELECT profile_scope FROM devices WHERE id = :id AND tenant_id = :t');
        $dStmt->execute([':id' => $devId, ':t' => $tenantId]);
        $dev = $dStmt->fetch();
        if (!$dev || $dev['profile_scope'] !== 'business') {
            Response::error(403, 'INBOUND_FORBIDDEN', 'Inbound ingestion is restricted to business-scoped gateways');
            return;
        }

        $senderRaw = (string) ($req->json['sender'] ?? '');
        $body = (string) ($req->json['body'] ?? '');
        if ($senderRaw === '' || $body === '') {
            Response::error(422, 'INVALID_INBOUND', 'sender and body are required');
            return;
        }
        $parsedBal = \SMSHarbor\Server\Support\CostAndQuota::parseCarrierBalanceFromSms($senderRaw, $body);
        if ($parsedBal !== null) {
            $simKey = !empty($req->json['app_sim_key']) ? (string) $req->json['app_sim_key'] : 'slot_0';
            \SMSHarbor\Server\Support\CostAndQuota::recordSimBalance($this->pdo, $tenantId, $devId, $simKey, $parsedBal, 'Toman');
        }
        $sender = \SMSHarbor\Server\Support\PhoneNormalizer::normalize($senderRaw);
        $now = Uuid::nowUtc();

        if (\SMSHarbor\Server\Support\ComplianceGuard::isStopKeyword($body)) {
            \SMSHarbor\Server\Support\ComplianceGuard::recordSuppression($this->pdo, $tenantId, $sender, 'STOP_KEYWORD');
        }

        $msgId = Uuid::v4();
        $encKey = (string) ($this->config['encryption_key_b64'] ?? '');
        $this->pdo->prepare(
            'INSERT INTO messages (id, tenant_id, direction, profile_scope, recipient_e164, sender_e164, body_enc, body_sha256, encoding, segment_count, transport, state, device_id, expires_at, created_at, updated_at)
             VALUES (:id, :t, :dir, :sc, :rec, :snd, :benc, :bh, :enc, 1, :tr, :st, :did, :exp, :ca, :ua)'
        )->execute([
            ':id' => $msgId, ':t' => $tenantId, ':dir' => 'inbound', ':sc' => 'business',
            ':rec' => 'business-gateway', ':snd' => $sender,
            ':benc' => Crypto::encrypt($body, $encKey), ':bh' => hash('sha256', $body),
            ':enc' => 'UCS-2', ':tr' => 'sms', ':st' => 'DELIVERED', ':did' => $devId,
            ':exp' => Uuid::addSecondsUtc(86400 * 30), ':ca' => $now, ':ua' => $now,
        ]);

        $this->pdo->prepare(
            'REPLACE INTO conversations (id, tenant_id, device_id, profile_scope, peer_e164, last_message_at, unread_count, is_archived)
             VALUES (:id, :t, :did, :sc, :peer, :lma, 1, 0)'
        )->execute([':id' => Uuid::v4(), ':t' => $tenantId, ':did' => $devId, ':sc' => 'business', ':peer' => $sender, ':lma' => $now]);

        $this->pdo->prepare('INSERT INTO transactional_outbox (id, tenant_id, event_type, payload_json, created_at) VALUES (:id, :t, :et, :pj, :ca)')
            ->execute([':id' => Uuid::v4(), ':t' => $tenantId, ':et' => 'sms.received', ':pj' => json_encode(['message_id' => $msgId, 'sender' => $sender, 'device_id' => $devId]), ':ca' => $now]);

        // If inbound SMS is an operator balance notification (e.g. contains مانده / اعتبار + تومان/ریال), update SIM credit
        if (preg_match('/(مانده|اعتبار|موجودی|balance)/ui', $body) === 1) {
            $ascii = str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹',','], ['0','1','2','3','4','5','6','7','8','9',''], $body);
            if (preg_match('/(\d{3,9})/', $ascii, $bm) === 1) {
                $bal = (int) $bm[1];
                if (preg_match('/(ریال|rial)/ui', $body) === 1 && $bal >= 10) {
                    $bal = (int) floor($bal / 10); // Convert Rial to Toman
                }
                $this->pdo->prepare('REPLACE INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :ua)')
                    ->execute([':k' => 'tenant_sim_credit:' . $tenantId, ':v' => (string) $bal, ':ua' => $now]);
            }
        }

        Response::json(202, ['id' => $msgId, 'ingested' => true]);
    }

    private function handleLogin(Request $req): void
    {
        $email = trim((string) ($req->json['email'] ?? ''));
        $password = (string) ($req->json['password'] ?? '');
        $totpCode = (string) ($req->json['totp_code'] ?? '');
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.password_hash, u.totp_enabled, u.totp_secret_enc, u.is_active, m.tenant_id
             FROM users u JOIN membership m ON m.user_id = u.id
             WHERE u.email = :e LIMIT 1'
        );
        $stmt->execute([':e' => $email]);
        $user = $stmt->fetch();
        if (!$user || !$user['is_active'] || !password_verify($password, $user['password_hash'])) {
            Response::error(401, 'INVALID_CREDENTIALS', 'Invalid email or password');
            return;
        }
        if (!empty($user['totp_enabled'])) {
            $secret = Crypto::decrypt((string) $user['totp_secret_enc'], (string) $this->config['encryption_key_b64']);
            if (!Totp::verify($secret, $totpCode)) {
                Response::error(401, 'INVALID_TOTP', 'Valid 2FA TOTP code required');
                return;
            }
        }
        $sessId = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $ttl = (int) ($this->config['security']['session_ttl_seconds'] ?? 43200);
        $this->pdo->prepare('INSERT INTO sessions (id, user_id, tenant_id, csrf_token, ip_hash, user_agent, expires_at, created_at) VALUES (:id, :u, :t, :cs, :ip, :ua, :exp, :ca)')
            ->execute([
                ':id' => $sessId,
                ':u' => $user['id'],
                ':t' => $user['tenant_id'],
                ':cs' => $csrf,
                ':ip' => hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
                ':ua' => substr($_SERVER['HTTP_USER_AGENT'] ?? 'unknown', 0, 250),
                ':exp' => Uuid::addSecondsUtc($ttl),
                ':ca' => Uuid::nowUtc(),
            ]);
        Response::json(200, ['session_id' => $sessId, 'csrf_token' => $csrf, 'tenant_id' => $user['tenant_id']]);
    }
}
