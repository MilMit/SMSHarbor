<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Http;

use PDO;
use SMSHarbor\Server\Support\Crypto;
use SMSHarbor\Server\Support\Uuid;

final class AuthMiddleware
{
    private PDO $pdo;
    private string $encKeyB64;
    private int $skewSeconds;

    public function __construct(PDO $pdo, string $encKeyB64, int $skewSeconds = 300)
    {
        $this->pdo = $pdo;
        $this->encKeyB64 = $encKeyB64;
        $this->skewSeconds = $skewSeconds;
    }

    public function authenticateApiKey(Request $req, string $requiredScope = ''): ?array
    {
        $authHeader = $req->header('authorization') ?? '';
        if (stripos($authHeader, 'Bearer ') !== 0) {
            return null;
        }
        $token = trim(substr($authHeader, 7));
        if ($token === '') {
            return null;
        }
        $hash = hash('sha256', $token);
        $stmt = $this->pdo->prepare(
            'SELECT k.id AS key_id, k.tenant_id, k.revoked_at, c.id AS client_id, c.scopes_json, c.allow_inbound_business
             FROM api_keys k JOIN api_clients c ON c.id = k.client_id
             WHERE k.key_hash = :h'
        );
        $stmt->execute([':h' => $hash]);
        $row = $stmt->fetch();
        if (!$row || $row['revoked_at'] !== null) {
            return null;
        }
        $scopes = json_decode((string) $row['scopes_json'], true) ?: [];
        if ($requiredScope !== '' && !in_array($requiredScope, $scopes, true) && !in_array('*', $scopes, true)) {
            return ['forbidden' => true];
        }
        $this->pdo->prepare('UPDATE api_keys SET last_used_at = :now WHERE id = :id')
            ->execute([':now' => Uuid::nowUtc(), ':id' => $row['key_id']]);
        return [
            'type' => 'api_key',
            'tenant_id' => $row['tenant_id'],
            'client_id' => $row['client_id'],
            'scopes' => $scopes,
            'allow_inbound_business' => (bool) $row['allow_inbound_business'],
        ];
    }

    public function authenticateDevice(Request $req, string $deviceId): ?array
    {
        $sig = $req->header('x-smsharbor-signature');
        $ts = $req->header('x-smsharbor-timestamp');
        $nonce = $req->header('x-smsharbor-nonce');
        if ($sig === null || $ts === null || $nonce === null || strlen($nonce) < 8) {
            return null;
        }
        if (!ctype_digit($ts) || abs(time() - (int) $ts) > $this->skewSeconds) {
            return null;
        }

        // Check replay cache
        $nonceHash = hash('sha256', $deviceId . ':' . $nonce);
        $nCheck = $this->pdo->prepare('SELECT nonce_hash FROM nonce_records WHERE nonce_hash = :nh');
        $nCheck->execute([':nh' => $nonceHash]);
        if ($nCheck->fetch()) {
            return null; // Replay detected
        }

        $stmt = $this->pdo->prepare(
            'SELECT ds.hmac_secret_enc, d.tenant_id, d.status
             FROM device_sessions ds JOIN devices d ON d.id = ds.device_id
             WHERE ds.device_id = :did AND ds.revoked_at IS NULL
             ORDER BY ds.key_version DESC LIMIT 1'
        );
        $stmt->execute([':did' => $deviceId]);
        $row = $stmt->fetch();
        if (!$row || $row['status'] === 'revoked') {
            return null;
        }

        $secret = Crypto::decrypt($row['hmac_secret_enc'], $this->encKeyB64);
        $expected = Crypto::canonicalDeviceSignature($req->method, $req->path, $ts, $nonce, $req->rawBody, $secret);
        if (!Crypto::verifyHmac($expected, $sig)) {
            return null;
        }

        // Record nonce
        $this->pdo->prepare('INSERT INTO nonce_records (nonce_hash, device_id, expires_at) VALUES (:nh, :did, :exp)')
            ->execute([':nh' => $nonceHash, ':did' => $deviceId, ':exp' => Uuid::addSecondsUtc($this->skewSeconds * 2)]);

        return [
            'type' => 'device',
            'tenant_id' => $row['tenant_id'],
            'device_id' => $deviceId,
        ];
    }

    public function authenticateSession(Request $req): ?array
    {
        $sessId = $req->header('x-smsharbor-session') ?? ($_COOKIE['smsharbor_session'] ?? '');
        if ($sessId === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT user_id, tenant_id, csrf_token, expires_at FROM sessions WHERE id = :id');
        $stmt->execute([':id' => $sessId]);
        $row = $stmt->fetch();
        if (!$row || $row['expires_at'] < Uuid::nowUtc()) {
            return null;
        }
        return [
            'type' => 'session',
            'user_id' => $row['user_id'],
            'tenant_id' => $row['tenant_id'],
            'csrf_token' => $row['csrf_token'],
        ];
    }

    public function checkRateLimit(string $bucketKey, int $maxHits = 120, int $windowSeconds = 60): bool
    {
        $now = Uuid::nowUtc();
        $cutoff = Uuid::addSecondsUtc(-$windowSeconds);
        $stmt = $this->pdo->prepare('SELECT window_start, hit_count FROM rate_limits WHERE bucket_key = :k');
        $stmt->execute([':k' => $bucketKey]);
        $row = $stmt->fetch();
        if (!$row || $row['window_start'] < $cutoff) {
            $this->pdo->prepare('REPLACE INTO rate_limits (bucket_key, window_start, hit_count) VALUES (:k, :ws, 1)')
                ->execute([':k' => $bucketKey, ':ws' => $now]);
            return true;
        }
        if ((int) $row['hit_count'] >= $maxHits) {
            return false;
        }
        $this->pdo->prepare('UPDATE rate_limits SET hit_count = hit_count + 1 WHERE bucket_key = :k')
            ->execute([':k' => $bucketKey]);
        return true;
    }
}
