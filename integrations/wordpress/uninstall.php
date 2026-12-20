<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
delete_option('smsharbor_api_url');
delete_option('smsharbor_api_key');
delete_option('smsharbor_default_device_id');
delete_option('smsharbor_default_sim_id');
