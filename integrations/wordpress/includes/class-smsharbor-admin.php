<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SMSHarbor_WP_Admin
{
    public static function init(): void
    {
        add_action('admin_menu', static function (): void {
            add_options_page(
                __('SMSHarbor Settings', 'smsharbor'),
                __('SMSHarbor', 'smsharbor'),
                'manage_options',
                'smsharbor-settings',
                [self::class, 'render_page']
            );
        });
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('rest_api_init', [self::class, 'register_webhook_route']);
    }

    public static function register_settings(): void
    {
        register_setting('smsharbor_settings', 'smsharbor_api_url', ['sanitize_callback' => 'esc_url_raw', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_api_key', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_webhook_secret', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_default_device_id', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_default_sim_id', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_wc_admin_phone', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_wc_tpl_processing', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_wc_tpl_completed', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
        register_setting('smsharbor_settings', 'smsharbor_wc_tpl_cancelled', ['sanitize_callback' => 'sanitize_text_field', 'autoload' => false]);
    }

    public static function register_webhook_route(): void
    {
        register_rest_route('smsharbor/v1', '/webhook', [
            'methods' => 'POST',
            'permission_callback' => '__return_true',
            'callback' => static function ($request) {
                $secret = (string) get_option('smsharbor_webhook_secret', '');
                $ts = (string) $request->get_header('x-smsharbor-timestamp');
                $sig = (string) $request->get_header('x-smsharbor-signature');
                $raw = (string) $request->get_body();
                if ($secret === '' || !SMSHarbor_WP_Client::verify_webhook_signature($ts, $raw, $sig, $secret)) {
                    return new \WP_REST_Response(['error' => 'invalid_signature'], 401);
                }
                $data = json_decode($raw, true);
                do_action('smsharbor_webhook_received', is_array($data) ? $data : []);
                return new \WP_REST_Response(['ok' => true], 200);
            },
        ]);
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'smsharbor'));
        }
        $test_result = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['smsharbor_test_send'])) {
            check_admin_referer('smsharbor_test_send_action', 'smsharbor_test_nonce');
            $to = sanitize_text_field((string) ($_POST['test_recipient'] ?? ''));
            $msg = sanitize_text_field((string) ($_POST['test_message'] ?? 'SMSHarbor test message'));
            $res = SMSHarbor_WP_Client::send_sms($to, $msg, 'wp_test_' . wp_generate_uuid4());
            $test_result = !empty($res['ok'])
                ? esc_html__('Queued (HTTP 202 — not yet delivered).', 'smsharbor')
                : esc_html__('Failed: ', 'smsharbor') . esc_html((string) ($res['error'] ?? 'HTTP ' . ($res['http_status'] ?? 0)));
        }

        echo '<div class="wrap"><h1>' . esc_html__('SMSHarbor for WordPress & WooCommerce', 'smsharbor') . '</h1>';
        echo '<form method="post" action="options.php">';
        settings_fields('smsharbor_settings');
        echo '<table class="form-table">';
        echo '<tr><th>' . esc_html__('API Base URL (HTTPS)', 'smsharbor') . '</th><td><input type="url" name="smsharbor_api_url" value="' . esc_attr((string) get_option('smsharbor_api_url', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('Scoped API Key', 'smsharbor') . '</th><td><input type="password" name="smsharbor_api_key" value="' . esc_attr((string) get_option('smsharbor_api_key', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('Webhook Signing Secret', 'smsharbor') . '</th><td><input type="password" name="smsharbor_webhook_secret" value="' . esc_attr((string) get_option('smsharbor_webhook_secret', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('Default Device ID', 'smsharbor') . '</th><td><input type="text" name="smsharbor_default_device_id" value="' . esc_attr((string) get_option('smsharbor_default_device_id', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('Default SIM ID', 'smsharbor') . '</th><td><input type="text" name="smsharbor_default_sim_id" value="' . esc_attr((string) get_option('smsharbor_default_sim_id', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('WooCommerce Admin Alert Phone', 'smsharbor') . '</th><td><input type="text" name="smsharbor_wc_admin_phone" placeholder="+98912..." value="' . esc_attr((string) get_option('smsharbor_wc_admin_phone', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('Template: Processing', 'smsharbor') . '</th><td><input type="text" name="smsharbor_wc_tpl_processing" placeholder="Order #{order_id} is processing." value="' . esc_attr((string) get_option('smsharbor_wc_tpl_processing', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('Template: Completed', 'smsharbor') . '</th><td><input type="text" name="smsharbor_wc_tpl_completed" placeholder="Order #{order_id} completed. Tracking: {tracking_number}" value="' . esc_attr((string) get_option('smsharbor_wc_tpl_completed', '')) . '" class="regular-text"></td></tr>';
        echo '<tr><th>' . esc_html__('Template: Cancelled', 'smsharbor') . '</th><td><input type="text" name="smsharbor_wc_tpl_cancelled" placeholder="Order #{order_id} was cancelled." value="' . esc_attr((string) get_option('smsharbor_wc_tpl_cancelled', '')) . '" class="regular-text"></td></tr>';
        echo '</table>';
        submit_button();
        echo '</form>';

        echo '<hr><h2>' . esc_html__('Send Test SMS (Owner-Approved Recipient)', 'smsharbor') . '</h2>';
        if ($test_result !== '') {
            echo '<div class="notice notice-info"><p>' . $test_result . '</p></div>';
        }
        echo '<form method="post">';
        wp_nonce_field('smsharbor_test_send_action', 'smsharbor_test_nonce');
        echo '<input type="text" name="test_recipient" placeholder="+989123456789" required class="regular-text"> ';
        echo '<input type="text" name="test_message" value="SMSHarbor WordPress Test" required class="regular-text"> ';
        echo '<button type="submit" name="smsharbor_test_send" class="button button-secondary">' . esc_html__('Queue Test SMS', 'smsharbor') . '</button>';
        echo '</form>';

        $wpLogs = get_option('smsharbor_wp_logs', []);
        if (is_array($wpLogs) && !empty($wpLogs)) {
            echo '<hr><h2>' . esc_html__('Recent SMSHarbor Dispatch Log', 'smsharbor') . '</h2>';
            echo '<table class="widefat striped"><thead><tr><th>Time (UTC)</th><th>Recipient</th><th>Status</th><th>Message ID</th></tr></thead><tbody>';
            foreach ($wpLogs as $lg) {
                echo '<tr><td>' . esc_html((string) ($lg['time'] ?? '')) . '</td><td>' . esc_html((string) ($lg['recipient'] ?? '')) . '</td><td>' . esc_html((string) ($lg['status'] ?? '')) . '</td><td><code>' . esc_html((string) ($lg['ref'] ?? '')) . '</code></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }
}
