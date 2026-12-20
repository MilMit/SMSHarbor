<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Optional consented outbound OTP helper.
 * Never reads or forwards incoming OTPs; hashes tokens with wp_salt('auth').
 */
final class SMSHarbor_WP_OTP
{
    public static function init(): void {}

    public static function issue_otp(string $phone, int $ttl_seconds = 180): array
    {
        $code = (string) random_int(100000, 999999);
        $hash = hash_hmac('sha256', $code, wp_salt('auth'));
        $key  = 'smsharbor_otp_' . hash('sha256', $phone);
        set_transient($key, ['hash' => $hash, 'attempts' => 0], $ttl_seconds);

        $res = SMSHarbor_WP_Client::send_sms(
            $phone,
            sprintf('Your verification code is %s. Valid for %d minutes.', $code, (int) ceil($ttl_seconds / 60)),
            'otp_' . bin2hex(random_bytes(8)),
            ['ttl_seconds' => max(60, $ttl_seconds - 10)]
        );
        return ['queued' => !empty($res['ok'])];
    }

    public static function verify_otp(string $phone, string $code): bool
    {
        $key  = 'smsharbor_otp_' . hash('sha256', $phone);
        $data = get_transient($key);
        if (!is_array($data) || ($data['attempts'] ?? 0) >= 5) {
            return false;
        }
        $expected = (string) ($data['hash'] ?? '');
        $provided = hash_hmac('sha256', $code, wp_salt('auth'));
        if (hash_equals($expected, $provided)) {
            delete_transient($key);
            return true;
        }
        $data['attempts'] = (int) ($data['attempts'] ?? 0) + 1;
        set_transient($key, $data, 180);
        return false;
    }
}
