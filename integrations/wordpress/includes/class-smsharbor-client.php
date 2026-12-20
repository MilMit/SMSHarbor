<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SMSHarbor_WP_Client
{
    public static function send_sms(string $recipient, string $body, string $idempotency_key, array $opts = []): array
    {
        $endpoint = rtrim((string) get_option('smsharbor_api_url', ''), '/');
        $api_key  = (string) get_option('smsharbor_api_key', '');
        if ($endpoint === '' || $api_key === '') {
            return ['ok' => false, 'error' => 'SMSHarbor API URL or key not configured'];
        }

        $payload = [
            'recipient'        => $recipient,
            'body'             => $body,
            'transport'        => 'sms',
            'priority'         => $opts['priority'] ?? 'normal',
            'client_reference' => $opts['client_reference'] ?? 'wordpress',
            'device_id'        => $opts['device_id'] ?? (get_option('smsharbor_default_device_id', '') ?: null),
            'sim_id'           => $opts['sim_id'] ?? (get_option('smsharbor_default_sim_id', '') ?: null),
            'ttl_seconds'      => (int) ($opts['ttl_seconds'] ?? 3600),
        ];

        $response = wp_safe_remote_post($endpoint . '/api/v1/messages', [
            'timeout' => 8,
            'headers' => [
                'Authorization'   => 'Bearer ' . $api_key,
                'Content-Type'    => 'application/json; charset=utf-8',
                'Idempotency-Key' => $idempotency_key,
            ],
            'body' => wp_json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            self::append_log($recipient, 'ERROR', $response->get_error_message());
            return ['ok' => false, 'error' => $response->get_error_message()];
        }
        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        self::append_log($recipient, $code === 202 ? 'QUEUED (202)' : ('HTTP_' . $code), (string) ($data['id'] ?? ''));
        // HTTP 202 means QUEUED only, never delivered.
        return ['ok' => $code === 202, 'http_status' => $code, 'data' => $data];
    }

    private static function append_log(string $recipient, string $status, string $ref): void
    {
        $logs = get_option('smsharbor_wp_logs', []);
        if (!is_array($logs)) $logs = [];
        array_unshift($logs, [
            'time'      => gmdate('Y-m-d H:i:s'),
            'recipient' => $recipient,
            'status'    => $status,
            'ref'       => $ref,
        ]);
        update_option('smsharbor_wp_logs', array_slice($logs, 0, 25), false);
    }

    public static function verify_webhook_signature(string $timestamp, string $raw_body, string $signature, string $secret): bool
    {
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $raw_body, $secret);
        return hash_equals($expected, strtolower($signature));
    }
}
