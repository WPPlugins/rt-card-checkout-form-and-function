<?php
if (!defined('ABSPATH')) { exit; }

class RTFFP_Loader {
	public static function load_wc_classes() {
		if (!class_exists('WC_Payment_Gateway')) {
			return; // WooCommerce absent or inactive: stay quiet, register nothing.
		}
		self::migrate_prefix();
		self::upgrade_titles();
		require_once RTFFP_PLUGIN_DIR . 'includes/class-rtffp-api.php';
		require_once RTFFP_PLUGIN_DIR . 'includes/class-rtffp-gateway.php';
		require_once RTFFP_PLUGIN_DIR . 'includes/class-rtffp-blocks.php';
		require_once RTFFP_PLUGIN_DIR . 'includes/class-rtffp-payments.php';
		RTFFP_Payments::init();
		add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
			$registry->register(new RTFFP_Blocks_Gateway());
		});
		add_filter('woocommerce_payment_gateways', function ($gateways) {
			$gateways[] = 'RTFFP_Gateway';
			return $gateways;
		});
	}

	/**
	 * 1.0.0 renamed the plugin's stored settings from nc2_ to rtffp_ (WordPress.org
	 * prefix rule). Copies them once and removes the old ones; nothing else changes.
	 */
	public static function migrate_prefix() {
		if (get_option('rtffp_prefix_migrated')) { return; }
		foreach (array('api_base', 'api_key', 'api_secret', 'plan_base', 'coaching_first', 'sandbox_mode', 'titles_version') as $name) {
			$old = get_option('nc2_' . $name, null);
			if ($old !== null && get_option('rtffp_' . $name, null) === null) {
				update_option('rtffp_' . $name, $old);
			}
			delete_option('nc2_' . $name);
		}
		$key = 'woocommerce_' . RTFFP_GATEWAY_ID . '_settings';
		$settings = get_option($key, array());
		if (is_array($settings) && $settings) {
			foreach (array('sandbox_mode', 'api_key', 'api_secret', 'sandbox_key', 'sandbox_secret') as $name) {
				if (array_key_exists('nc2_' . $name, $settings)) {
					if (!array_key_exists('rtffp_' . $name, $settings)) { $settings['rtffp_' . $name] = $settings['nc2_' . $name]; }
					unset($settings['nc2_' . $name]);
				}
			}
			update_option($key, $settings);
		}
		update_option('rtffp_prefix_migrated', 1);
	}

	/**
	 * Founder 26 Nov: the checkout says "Form and Function payments". A title or
	 * subtitle still equal to an old default is replaced once; one the merchant
	 * wrote themselves is kept.
	 */
	public static function upgrade_titles() {
		if (get_option('rtffp_titles_version') === RTFFP_VERSION) { return; }
		$key = 'woocommerce_' . RTFFP_GATEWAY_ID . '_settings';
		$settings = get_option($key, array());
		if (is_array($settings) && $settings) {
			if (in_array((string) ($settings['title'] ?? ''), RTFFP_OLD_DEFAULT_TITLES, true)) { $settings['title'] = RTFFP_DEFAULT_TITLE; }
			if (in_array((string) ($settings['description'] ?? ''), RTFFP_OLD_DEFAULT_SUBTITLES, true)) { $settings['description'] = RTFFP_DEFAULT_SUBTITLE; }
			update_option($key, $settings);
		}
		update_option('rtffp_titles_version', RTFFP_VERSION);
	}

	public static function init() {
		add_action('admin_menu', function () {
			add_submenu_page('woocommerce', 'RTapp Coaching Payments for WooCommerce', 'RTapp Coaching Payments for WooCommerce', 'manage_woocommerce',
				'rtffp-settings', array('RTFFP_Loader', 'render_settings'));
		});
		add_action('admin_post_rtffp_save_settings', array('RTFFP_Loader', 'save_settings'));
	}

	public static function render_settings() {
		if (!current_user_can('manage_woocommerce')) { wp_die('Insufficient permissions.'); }
		$api_base  = rtffp_api_base(); // the address actually used
		echo '<div class="wrap"><h1>RTapp Coaching Payments for WooCommerce</h1><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="rtffp_save_settings">';
		wp_nonce_field('rtffp_settings_nonce', 'rtffp_nonce');
		echo '<table class="form-table"><tbody>';
		$key    = get_option('rtffp_api_key', '');
		$secret = get_option('rtffp_api_secret', '') ? str_repeat('•', 12) : '';
		echo '<tr><th>RT API base</th><td><input name="rtffp_api_base" type="url" value="' . esc_attr($api_base) . '" class="regular-text"></td></tr>';
		echo '<tr><th>RT public key</th><td><input name="rtffp_api_key" type="text" value="' . esc_attr($key) . '" class="regular-text"></td></tr>';
		echo '<tr><th>RT secret key</th><td><input name="rtffp_api_secret" type="password" value="" placeholder="' . esc_attr($secret) . '" class="regular-text"><p class="description">Signs requests locally; never sent to anyone.</p></td></tr>';
		echo '</tbody></table><p><button class="button button-primary">Save</button></p></form></div>';
	}

	public static function save_settings() {
		if (!current_user_can('manage_woocommerce') || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['rtffp_nonce'] ?? '')), 'rtffp_settings_nonce')) {
			wp_die('Invalid request.');
		}
		update_option('rtffp_api_base', esc_url_raw(wp_unslash($_POST['rtffp_api_base'] ?? RTFFP_DEFAULT_API_BASE)));
		if (!empty($_POST['rtffp_api_key'])) { update_option('rtffp_api_key', sanitize_text_field(wp_unslash($_POST['rtffp_api_key']))); }
		if (!empty($_POST['rtffp_api_secret'])) { update_option('rtffp_api_secret', sanitize_text_field(wp_unslash($_POST['rtffp_api_secret']))); }
		wp_safe_redirect(admin_url('admin.php?page=rtffp-settings&saved=1'));
		exit;
	}
}
