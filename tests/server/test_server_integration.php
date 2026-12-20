<?php
declare(strict_types=1);

require_once __DIR__ . '/../../server/src/Autoloader.php';

use SMSHarbor\Server\Database\Connection;
use SMSHarbor\Server\Database\Migrator;
use SMSHarbor\Server\Http\AuthMiddleware;
use SMSHarbor\Server\Http\Request;
use SMSHarbor\Server\Queue\QueueService;
use SMSHarbor\Server\Queue\StateMachine;
use SMSHarbor\Server\Routing\RouterEngine;
use SMSHarbor\Server\Support\AutoResponder;
use SMSHarbor\Server\Support\ComplianceGuard;
use SMSHarbor\Server\Support\CostAndQuota;
use SMSHarbor\Server\Support\Crypto;
use SMSHarbor\Server\Support\JalaliAndQuietHours;
use SMSHarbor\Server\Support\PhoneNormalizer;
use SMSHarbor\Server\Support\SsrfGuard;
use SMSHarbor\Server\Support\Totp;
use SMSHarbor\Server\Support\Uuid;
use SMSHarbor\Server\Webhook\OutboxDispatcher;

$pdo = Connection::make(['driver' => 'sqlite', 'sqlite_path' => ':memory:']);
Migrator::migrate($pdo, 'sqlite', __DIR__ . '/../../server/migrations');

$encKey = base64_encode(random_bytes(32));
$tenantId = Uuid::v4();
$devId = Uuid::v4();
$now = Uuid::nowUtc();

$pdo->prepare('INSERT INTO tenants (id, name, slug, profile_mode, created_at) VALUES (?, ?, ?, ?, ?)')
    ->execute([$tenantId, 'Test Org', 'test-org', 'business', $now]);
$pdo->prepare('INSERT INTO devices (id, tenant_id, name, platform, os_version, app_version, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$devId, $tenantId, 'Pixel Test', 'android', '14', '0.9.0-pre', 'online', $now]);

$devSecret = bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO device_sessions (id, device_id, tenant_id, hmac_secret_enc, key_version, created_at) VALUES (?, ?, ?, ?, 1, ?)')
    ->execute([Uuid::v4(), $devId, $tenantId, Crypto::encrypt($devSecret, $encKey), $now]);

// 1. PhoneNormalizer & Segmentation
assert(PhoneNormalizer::normalize('۰۹۱۲۳۴۵۶۷۸۹') === '+989123456789');
assert(PhoneNormalizer::normalize('00989123456789') === '+989123456789');
$segFa = PhoneNormalizer::estimateSegments('سلام SMSHarbor');
assert($segFa['encoding'] === 'UCS-2' && $segFa['segments'] === 1);

// 2. SSRF Guard
$ssrfBlocked = 0;
foreach (['http://example.com/hook', 'https://127.0.0.1/hook', 'https://169.254.169.254/latest'] as $badUrl) {
    try {
        SsrfGuard::validateWebhookUrl($badUrl, false);
    } catch (\InvalidArgumentException $e) {
        $ssrfBlocked++;
    }
}
assert($ssrfBlocked === 3);

// 3. Queue Idempotency + Claim + Ack + Stale Fencing Token + UNKNOWN handling
$q = new QueueService($pdo, $encKey, 60);
$res1 = $q->enqueue($tenantId, ['recipient' => '09123456789', 'body' => 'Test order #101'], 'idem-key-101');
assert($res1['status'] === 202 && $res1['body']['state'] === 'QUEUED');

// Exact retry returns same 202
$res1Retry = $q->enqueue($tenantId, ['recipient' => '09123456789', 'body' => 'Test order #101'], 'idem-key-101');
assert($res1Retry['status'] === 202 && $res1Retry['body']['id'] === $res1['body']['id']);

// Different payload with same key -> 409
$resConflict = $q->enqueue($tenantId, ['recipient' => '09123456789', 'body' => 'DIFFERENT BODY'], 'idem-key-101');
assert($resConflict['status'] === 409);

// Claim job
$jobs = $q->claimJobs($tenantId, $devId, 5);
assert(count($jobs) === 1);
$job = $jobs[0];

// Stale fencing token fails
$staleRejected = false;
try {
    $q->ackJob($tenantId, $devId, $job['job_id'], 'wrong_token', $job['lease_generation']);
} catch (\DomainException $e) {
    $staleRejected = true;
}
assert($staleRejected);

// Valid ACK succeeds
$q->ackJob($tenantId, $devId, $job['job_id'], $job['lease_token'], $job['lease_generation']);
$q->reportEvent($tenantId, $devId, $job['job_id'], 'SENDING', $job['lease_generation']);
$q->reportEvent($tenantId, $devId, $job['job_id'], 'SENT', $job['lease_generation']);
$q->reportEvent($tenantId, $devId, $job['job_id'], 'DELIVERED', $job['lease_generation']);

// Forbidden transition from DELIVERED -> FAILED
$forbiddenCaught = false;
try {
    StateMachine::assertTransition('DELIVERED', 'FAILED', 'device');
} catch (\DomainException $e) {
    $forbiddenCaught = true;
}
assert($forbiddenCaught);

// 4. Device HMAC + Nonce Replay Protection
$auth = new AuthMiddleware($pdo, $encKey, 300);
$ts = (string) time();
$nonce = 'nonce_unique_123456';
$body = '{"battery_pct":90}';
$sig = Crypto::canonicalDeviceSignature('POST', "/api/v1/devices/$devId/heartbeat", $ts, $nonce, $body, $devSecret);
$req = new Request('POST', "/api/v1/devices/$devId/heartbeat", [], [
    'x-smsharbor-signature' => $sig,
    'x-smsharbor-timestamp' => $ts,
    'x-smsharbor-nonce' => $nonce,
], $body);
assert($auth->authenticateDevice($req, $devId) !== null);
// Replay with same nonce must fail
assert($auth->authenticateDevice($req, $devId) === null);

// 5. TOTP 2FA verification
$totpSecret = Totp::generateSecret();
$totpCode = Totp::code($totpSecret);
assert(Totp::verify($totpSecret, $totpCode) === true);
assert(Totp::verify($totpSecret, '000000') === false || $totpCode === '000000');

// 6. OutboxDispatcher with mock HTTPS transport (verifies HMAC signature & delivery log)
$whSecret = 'whsec_integration_test';
$pdo->prepare('INSERT INTO webhooks (id, tenant_id, url, events_json, secret_enc, created_at) VALUES (?, ?, ?, ?, ?, ?)')
    ->execute([Uuid::v4(), $tenantId, 'https://example.com/webhook', '["*"]', Crypto::encrypt($whSecret, $encKey), $now]);

$dispatcher = new OutboxDispatcher($pdo, $encKey, false);
$capturedHeaders = [];
$dispatchedCount = $dispatcher->dispatchBatch(10, function (string $url, array $headers, string $payload) use (&$capturedHeaders) {
    $capturedHeaders = $headers;
    return ['status' => 200, 'body' => 'ok'];
});
assert($dispatchedCount >= 1);
assert(count($capturedHeaders) === 4);

// 7. RouterEngine Iranian carrier affinity + ComplianceGuard STOP suppression
assert(RouterEngine::detectIranianCarrier('+989123456789') === 'MCI');
assert(RouterEngine::detectIranianCarrier('+989351234567') === 'Irancell');
assert(RouterEngine::detectIranianCarrier('+989201234567') === 'Rightel');
assert(ComplianceGuard::isStopKeyword('لغو') === true);
assert(ComplianceGuard::isStopKeyword('STOP') === true);
ComplianceGuard::recordSuppression($pdo, $tenantId, '+989129998877', 'STOP');
$supBlocked = false;
try {
    $q->enqueue($tenantId, ['recipient' => '+989129998877', 'body' => 'Should block'], 'idem-sup-1');
} catch (\DomainException $e) {
    $supBlocked = true;
}
assert($supBlocked === true);

// 8. Jalali, Quiet Hours, Cost/Quota, AutoResponder
[$jy, $jm, $jd] = JalaliAndQuietHours::toJalali(2026, 3, 21);
assert($jy === 1405 && $jm === 1 && $jd === 1);
$nightUtc = new \DateTimeImmutable('2026-12-20 20:00:00', new \DateTimeZone('UTC')); // 23:30 Tehran
assert(JalaliAndQuietHours::deferIfQuietHours('normal', $nightUtc) !== null);
assert(JalaliAndQuietHours::deferIfQuietHours('high', $nightUtc) === null);

$cost = CostAndQuota::tenantSegmentCost($pdo, $tenantId, 1500);
assert($cost['total_segments'] >= 1 && $cost['estimated_cost'] >= 1500);

$reply = AutoResponder::matchReply($pdo, $tenantId, '+989120001122', 'ping');
assert($reply === 'SMSHarbor Business Gateway OK');
assert(AutoResponder::matchReply($pdo, $tenantId, '+989120001122', 'ping') === null); // Cooldown blocks loop

// 9. Per-SIM low-balance alert + smart routing deprioritization + scheduled release
$pdo->prepare('REPLACE INTO sim_cards (id, device_id, tenant_id, app_sim_key, slot_index, display_label, carrier_name, is_esim, is_active, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute(['sim-a', $devId, $tenantId, 'slot_0', 0, 'SIM 1', 'MCI', 0, 1, $now]);
$pdo->prepare('REPLACE INTO sim_cards (id, device_id, tenant_id, app_sim_key, slot_index, display_label, carrier_name, is_esim, is_active, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute(['sim-b', $devId, $tenantId, 'slot_1', 1, 'SIM 2', 'Irancell', 0, 1, $now]);
CostAndQuota::recordSimBalance($pdo, $tenantId, $devId, 'slot_0', 1200, 'Toman', 5000);
CostAndQuota::recordSimBalance($pdo, $tenantId, $devId, 'slot_1', 35000, 'Toman', 5000);

$lowNotif = $pdo->query("SELECT COUNT(*) FROM notifications WHERE title LIKE 'Low SIM Balance:%'")->fetchColumn();
assert((int) $lowNotif >= 1);
$lowOutbox = $pdo->query("SELECT COUNT(*) FROM transactional_outbox WHERE event_type = 'sim.low_balance'")->fetchColumn();
assert((int) $lowOutbox >= 1);

$selRoute = (new RouterEngine($pdo))->selectRoute($tenantId, '+989120001122');
assert($selRoute['sim_id'] === 'sim-b'); // Deprioritizes low-balance slot_0 in favor of slot_1

$schRes = $q->enqueue($tenantId, ['recipient' => '+989120001122', 'body' => 'Scheduled test', 'scheduled_at' => '2030-01-01 08:00:00'], 'idem-sch-1');
assert($schRes['body']['state'] === 'SCHEDULED');
$q->releaseScheduledNow($tenantId, $schRes['body']['id'], 'operator');
$stAfter = $pdo->prepare('SELECT state FROM messages WHERE id = :id');
$stAfter->execute([':id' => $schRes['body']['id']]);
assert($stAfter->fetchColumn() === 'QUEUED');

// 10. Carrier SMS balance parser + Pseudo-cron releaseDueScheduled
assert(CostAndQuota::parseCarrierBalanceFromSms('141', 'اعتبار شما ۴۷۰,۰۰۰ ریال است') === 47000);
assert(CostAndQuota::parseCarrierBalanceFromSms('140', 'مانده شارژ: 12,500 تومان') === 12500);
assert(CostAndQuota::parseCarrierBalanceFromSms('+989120001122', 'سلام خوبی') === null);

$dueRes = $q->enqueue($tenantId, ['recipient' => '+989120001122', 'body' => 'Due pseudo-cron', 'scheduled_at' => '2020-01-01 00:00:00'], 'idem-due-1');
assert($dueRes['body']['state'] === 'SCHEDULED');
assert($q->releaseDueScheduled($tenantId, 10) >= 1);
$stAfter->execute([':id' => $dueRes['body']['id']]);
assert($stAfter->fetchColumn() === 'QUEUED');

// 11. Custom Timezone Quiet Hours & Retention Cleanup
assert(JalaliAndQuietHours::deferIfQuietHours('normal', new \DateTimeImmutable('2026-12-20 23:00:00', new \DateTimeZone('UTC')), 22, 8, 'UTC') === '2026-12-21 08:00:00');
assert(JalaliAndQuietHours::deferIfQuietHours('normal', new \DateTimeImmutable('2026-12-20 12:00:00', new \DateTimeZone('UTC')), 22, 8, 'UTC') === null);

$pdo->prepare('INSERT INTO pairing_tokens (id, tenant_id, token_hash, scopes_json, expires_at, created_at) VALUES (?,?,?,?,?,?)')
    ->execute([Uuid::v4(), $tenantId, 'expired-hash', '["gateway"]', '2020-01-01 00:00:00', '2020-01-01 00:00:00']);
$retRes = $q->runRetentionCleanup($tenantId, 90, true);
assert($retRes['skipped'] === false && $retRes['pairing_tokens'] >= 1);
$retSkip = $q->runRetentionCleanup($tenantId, 90, false);
assert($retSkip['skipped'] === true);

// 12. Rule-Based Routing
$pdo->prepare('REPLACE INTO system_settings (setting_key, setting_value, updated_at) VALUES (?,?,?)')
    ->execute(['routing_rules:' . $tenantId, json_encode([['match' => 'wordpress', 'device_id' => $devId, 'sim_id' => 'sim-b']]), $now]);
$ruleRoute = (new RouterEngine($pdo))->selectRoute($tenantId, '+989120001122', null, null, 'normal', 'wordpress');
assert($ruleRoute['device_id'] === $devId && $ruleRoute['sim_id'] === 'sim-b' && $ruleRoute['reason'] === 'rule:wordpress');

echo "PHP Server Integration Tests: ALL PASS (idempotency, fencing, state machine, SSRF, HMAC replay, TOTP, OutboxDispatcher, Routing, STOP, Jalali, QuietHours, Cost, AutoResponder, LowBalance, Scheduled, CarrierParser, PseudoCron, Timezone, Retention, RuleRouting)\n";
