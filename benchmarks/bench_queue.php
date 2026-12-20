<?php
declare(strict_types=1);

require_once __DIR__ . '/../server/src/Autoloader.php';

use SMSHarbor\Server\Database\Connection;
use SMSHarbor\Server\Database\Migrator;
use SMSHarbor\Server\Queue\QueueService;
use SMSHarbor\Server\Support\Uuid;

$pdo = Connection::make(['driver' => 'sqlite', 'sqlite_path' => ':memory:']);
Migrator::migrate($pdo, 'sqlite', __DIR__ . '/../server/migrations');

$encKey = base64_encode(random_bytes(32));
$tId = Uuid::v4();
$dId = Uuid::v4();
$now = Uuid::nowUtc();
$pdo->prepare('INSERT INTO tenants (id, name, slug, profile_mode, created_at) VALUES (?, ?, ?, ?, ?)')->execute([$tId, 'Bench', 'bench', 'business', $now]);
$pdo->prepare('INSERT INTO devices (id, tenant_id, name, platform, os_version, app_version, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$dId, $tId, 'BenchDev', 'android', '14', '0.9.0-pre', 'online', $now]);

$q = new QueueService($pdo, $encKey, 60);
$count = 100;
$start = microtime(true);
for ($i = 0; $i < $count; $i++) {
    $q->enqueue($tId, ['recipient' => '+989123456789', 'body' => "Bench #$i"], "bench_$i");
}
$enqSec = microtime(true) - $start;

$claimStart = microtime(true);
$claimed = 0;
while (count($batch = $q->claimJobs($tId, $dId, 20)) > 0) {
    foreach ($batch as $j) {
        $q->ackJob($tId, $dId, $j['job_id'], $j['lease_token'], $j['lease_generation']);
        $claimed++;
    }
}
$claimSec = microtime(true) - $claimStart;

echo sprintf("SYNTHETIC HOST BENCHMARK (SQLite :memory:): enqueued=%d in %.3fs (%.1f/s), claimed+acked=%d in %.3fs (%.1f/s)\n",
    $count, $enqSec, $count / max(0.001, $enqSec), $claimed, $claimSec, $claimed / max(0.001, $claimSec));
