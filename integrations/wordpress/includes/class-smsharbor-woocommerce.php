<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SMSHarbor_WP_WooCommerce
{
    private const ALLOWED_VARS = ['customer_name', 'order_id', 'order_total', 'order_status', 'site_name', 'site_url', 'tracking_number', 'payment_status'];

    public static function init(): void
    {
        add_action('woocommerce_order_status_changed', [self::class, 'on_order_status_changed'], 20, 4);
    }

    public static function on_order_status_changed(int $order_id, string $from_status, string $to_status, $order): void
    {
        if (!$order || !method_exists($order, 'get_billing_phone')) {
            return;
        }
        $phone = trim((string) $order->get_billing_phone());
        if ($phone === '') {
            return;
        }
        // Debounce duplicate hooks per order + target status
        $debounce_key = '_smsharbor_sent_' . sanitize_key($to_status);
        if ($order->get_meta($debounce_key)) {
            return;
        }

        $vars = [
            'customer_name'  => trim((string) $order->get_billing_first_name()),
            'order_id'       => (string) $order->get_id(),
            'order_total'    => (string) $order->get_total(),
            'order_status'   => $to_status,
            'site_name'      => (string) get_bloginfo('name'),
            'site_url'       => (string) home_url(),
            'tracking_number'=> (string) $order->get_meta('_tracking_number'),
            'payment_status' => $order->is_paid() ? 'paid' : 'pending',
        ];
        $tplKey = 'smsharbor_wc_tpl_' . sanitize_key($to_status);
        $defaultTpl = 'Order #{order_id} on {site_name} is now {order_status}.';
        $tpl = trim((string) get_option($tplKey, '')) ?: $defaultTpl;
        $body = self::render_template($tpl, $vars);
        $idem = 'wc_' . $order->get_id() . '_' . $to_status;

        $res = SMSHarbor_WP_Client::send_sms($phone, $body, $idem, ['client_reference' => 'woocommerce']);
        if (!empty($res['ok'])) {
            $order->update_meta_data($debounce_key, gmdate('c'));
            $order->save_meta_data();
        }

        $adminPhone = trim((string) get_option('smsharbor_wc_admin_phone', ''));
        if ($adminPhone !== '' && in_array($to_status, ['processing', 'on-hold', 'failed'], true)) {
            $adminMsg = self::render_template('Admin Alert: Order #{order_id} ({order_total}) -> {order_status}', $vars);
            SMSHarbor_WP_Client::send_sms($adminPhone, $adminMsg, 'wc_adm_' . $order->get_id() . '_' . $to_status, ['client_reference' => 'woocommerce_admin']);
        }
    }

    public static function render_template(string $template, array $vars): string
    {
        foreach (self::ALLOWED_VARS as $key) {
            $val = isset($vars[$key]) ? (string) $vars[$key] : '';
            $template = str_replace('{' . $key . '}', $val, $template);
        }
        return $template;
    }
}
