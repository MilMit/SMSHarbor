<?php
declare(strict_types=1);

namespace SMSHarbor\Sdk;

final class Client
{
    private string $baseUrl;
    private string $apiKey;
    private int $timeout;

    public function __construct(string $baseUrl, string $apiKey, int $timeout = 10)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
    }

    public function send(string $recipient, string $body, string $idempotencyKey, array $options = []): array
    {
        return $this->request('POST', '/api/v1/messages', array_merge($options, [
            'recipient' => $recipient,
            'body' => $body,
        ]), ['Idempotency-Key: ' . $idempotencyKey]);
    }

    public function getMessage(string $id): array
    {
        return $this->request('GET', '/api/v1/messages/' . rawurlencode($id));
    }

    public function listDevices(): array
    {
        return $this->request('GET', '/api/v1/devices');
    }

    public static function verifyWebhook(string $timestamp, string $rawBody, string $signature, string $secret, int $maxSkew = 300): bool
    {
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > $maxSkew) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret), strtolower($signature));
    }

    private function request(string $method, string $path, ?array $payload = null, array $extraHeaders = []): array
    {
        $headers = array_merge([
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json; charset=utf-8',
        ], $extraHeaders);
        $opts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'timeout' => $this->timeout,
                'ignore_errors' => true,
            ],
        ];
        if ($payload !== null) {
            $opts['http']['content'] = json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        $ctx = stream_context_create($opts);
        $raw = @file_get_contents($this->baseUrl . $path, false, $ctx);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : ['error' => 'request_failed'];
    }
}
