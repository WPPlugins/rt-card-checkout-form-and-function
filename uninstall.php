<?php
/**
 * Removes this plugin's settings when it is deleted from WordPress.
 * Orders and their notes stay: they belong to the store.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}
foreach (array('woocommerce_nft_checkout_2_settings', 'rtffp_api_base', 'rtffp_api_key', 'rtffp_api_secret', 'rtffp_sandbox_mode', 'rtffp_titles_version', 'rtffp_prefix_migrated') as $rtffp_option) {
	delete_option($rtffp_option);
}
foreach (array('sandbox', 'live') as $rtffp_mode) {
	delete_transient('rtffp_gateway_status_' . $rtffp_mode);
}
