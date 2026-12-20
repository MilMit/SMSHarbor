<?php
/**
 * Plugin Name: SMSHarbor for WordPress & WooCommerce
 * Plugin URI: https://github.com/MilMit/smsharbor
 * Description: Self-hosted SMS gateway integration for WordPress and WooCommerce (HPOS-compatible). Your SIM. Your Messages. Your Control.
 * Version: 0.9.0-pre
 * Requires at least: 6.2
 * Requires PHP: 8.2
 * Author: MilMit
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: smsharbor
 * Domain Path: /languages
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('SMSHARBOR_WP_VERSION', '0.9.0-pre');
define('SMSHARBOR_WP_DIR', plugin_dir_path(__FILE__));

require_once SMSHARBOR_WP_DIR . 'includes/class-smsharbor-client.php';
require_once SMSHARBOR_WP_DIR . 'includes/class-smsharbor-admin.php';
require_once SMSHARBOR_WP_DIR . 'includes/class-smsharbor-woocommerce.php';
require_once SMSHARBOR_WP_DIR . 'includes/class-smsharbor-otp.php';

add_action('plugins_loaded', static function (): void {
    load_plugin_textdomain('smsharbor', false, dirname(plugin_basename(__FILE__)) . '/languages');
    SMSHarbor_WP_Admin::init();
    if (class_exists('WooCommerce')) {
        SMSHarbor_WP_WooCommerce::init();
    }
    SMSHarbor_WP_OTP::init();
});

// Declare WooCommerce HPOS compatibility
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
