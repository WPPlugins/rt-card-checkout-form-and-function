<?php
if (!defined('ABSPATH')) { exit; }

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * WooCommerce Blocks integration: makes the gateway selectable in the block
 * checkout. Place Order runs through the Store API, which validates the
 * checkout and calls RTFFP_Gateway::process_payment() — the redirect to the
 * RT payment page.
 */
final class RTFFP_Blocks_Gateway extends AbstractPaymentMethodType {

	protected $name = RTFFP_GATEWAY_ID;

	public function initialize() {
		$this->settings = get_option('woocommerce_' . RTFFP_GATEWAY_ID . '_settings', array());
	}

	public function is_active() {
		return ($this->settings['enabled'] ?? 'no') === 'yes' && RTFFP_API::gateway_on();
	}

	public function get_payment_method_script_handles() {
		$js = RTFFP_PLUGIN_DIR . 'assets/js/rtffp-blocks.js';
		wp_register_script(
			'rtffp-blocks',
			plugins_url('assets/js/rtffp-blocks.js', RTFFP_PLUGIN_FILE),
			array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n'),
			file_exists($js) ? (string) filemtime($js) : RTFFP_VERSION,
			true
		);
		return array('rtffp-blocks');
	}

	public function get_payment_method_data() {
		return array(
			'title'       => $this->settings['title'] ?? RTFFP_DEFAULT_TITLE,
			'description' => $this->settings['description'] ?? RTFFP_DEFAULT_SUBTITLE,
			'supports'    => array('products'),
			'minimum_cents' => (int) round(RTFFP_API::MIN_AMOUNT * 100),
			'minimum_notice' => RTFFP_API::minimum_notice(),
		);
	}
}
