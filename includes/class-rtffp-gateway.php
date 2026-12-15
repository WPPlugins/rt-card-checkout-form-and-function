<?php
if (!defined('ABSPATH')) { exit; }

/**
 * The WooCommerce gateway. process_payment sends the customer to the RT payment page
 * plan page (default) or straight to the RT payment page.
 */
class RTFFP_Gateway extends WC_Payment_Gateway {
	public function __construct() {
		$this->id = RTFFP_GATEWAY_ID;
		$this->method_title = 'RTapp Coaching Payments for WooCommerce';
		$this->method_description = 'Buyers pay by card on a secure payment page. The order shows the real products. A Form and Function coaching plan is sent after payment.';
		$this->has_fields = false;
		$this->init_form_fields();
		$this->init_settings();
		$this->title = $this->get_option('title', RTFFP_DEFAULT_TITLE);
		$this->description = $this->get_option('description', RTFFP_DEFAULT_SUBTITLE);
		add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled' => array('title' => 'Enable', 'type' => 'checkbox', 'default' => 'no'),
			'title'   => array('title' => 'Title', 'type' => 'text', 'description' => 'What buyers see at checkout.', 'default' => RTFFP_DEFAULT_TITLE),
			'description' => array('title' => 'Subtitle', 'type' => 'text', 'description' => 'Say which payment methods buyers can use. Only list ones that work.', 'default' => RTFFP_DEFAULT_SUBTITLE),
			'rtffp_sandbox_mode' => array('title' => 'Sandbox mode', 'type' => 'checkbox', 'description' => 'On while testing on dev: uses the sandbox key pair and marks checkouts sandbox. Off for live stores.', 'default' => 'yes'),
			// Connect with RT (1 Dec 2026): keys are set up by one click, never pasted.
			'rt_connect' => array('title' => 'RT account', 'type' => 'rt_connect'),
		);
	}

	/** The Connect with RT box (a big button, or "Connected to <business>"). */
	public function generate_rt_connect_html($key, $data) {
		$connect = $GLOBALS['rtffp_connect'] ?? null;
		if (!$connect) {
			return '';
		}
		return '<tr valign="top"><th scope="row" class="titledesc">' . esc_html($data['title'] ?? '') . '</th><td class="forminp">'
			. $connect->box_html() . '</td></tr>';
	}

	/** Hidden while RT has this checkout turned off (cached 60 s; shown if RT is unreachable). */
	public function is_available() {
		return parent::is_available() && RTFFP_API::gateway_on();
	}

	/** Under the card minimum the method stays visible but explains why (as RT NFT Checkout does). */
	public function get_description() {
		$description = parent::get_description();
		$total = (function_exists('WC') && WC() && WC()->cart) ? (float) WC()->cart->get_total('edit') : 0.0;
		return RTFFP_API::below_minimum($total) ? RTFFP_API::minimum_notice() : $description;
	}

	public function process_payment($order_id) {
		$order = wc_get_order($order_id);
		// Under RT's $5.00 card minimum: never create an RT link that cannot be paid.
		if (RTFFP_API::below_minimum($order->get_total())) {
			$message = RTFFP_API::minimum_notice();
			if (!defined('REST_REQUEST') || !REST_REQUEST) {
				wc_add_notice($message, 'error');
				return array('result' => 'failure');
			}
			throw new Exception($message); // phpcs:ignore
		}
		// Already paid (reload, double click after the webhook): never start a second payment.
		if ($order->is_paid()) {
			return array('result' => 'success', 'redirect' => $this->get_return_url($order));
		}
		$api = new RTFFP_API();
		$result = $api->create_checkout($order);
		if (is_wp_error($result)) {
			$data = (array) $result->get_error_data();
			// 409 = RT already holds a payment for this order. Ask RT once; if it
			// is paid, the order is marked paid and the shopper sees the thank-you page.
			if ((int) ($data['status'] ?? 0) === 409 && (string) RTFFP_Payments::meta($order, 'checkout_id') !== '') {
				RTFFP_Payments::lookup($order);
				$order = wc_get_order($order_id);
				if ($order->is_paid()) {
					return array('result' => 'success', 'redirect' => $this->get_return_url($order));
				}
				// Not paid yet: send the shopper back to the SAME RT payment, never a new one.
				if ((string) RTFFP_Payments::meta($order, 'pay_url') !== '') {
					return array('result' => 'success', 'redirect' => (string) RTFFP_Payments::meta($order, 'pay_url'));
				}
			}
			$order->add_order_note('Card payment could not start: ' . $result->get_error_message());
			// Block checkout (Store API) shows the thrown message; classic reads wc_add_notice.
			$message = __('We could not start your payment. Please try again in a minute, or contact the store.', 'rt-card-checkout-form-and-function');
			if (!defined('REST_REQUEST') || !REST_REQUEST) {
				wc_add_notice($message, 'error');
				return array('result' => 'failure');
			}
			throw new Exception($message); // phpcs:ignore
		}
		$order->update_meta_data('_rtffp_checkout_id', strtolower((string) $result['checkout_id']));
		$order->update_meta_data('_rtffp_mode', $api->mode);
		$order->update_meta_data('_rtffp_pay_url', esc_url_raw((string) $result['pay_url']));
		$order->save();
		if (!$order->has_status('pending')) {
			$order->update_status('pending', __('Waiting for the card payment.', 'rt-card-checkout-form-and-function'));
		}
		// Founder 25 Nov: nothing is shown as delivered before payment. The
		// shopper always goes straight to the RT payment page; plans are
		// delivered after the paid webhook (action rtffp_order_paid).
		return array('result' => 'success', 'redirect' => $result['pay_url']);
	}
}
