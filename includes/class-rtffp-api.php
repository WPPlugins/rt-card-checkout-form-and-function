<?php
if (!defined('ABSPATH')) { exit; }

/**
 * RT API client for NFT Checkout 2.
 *
 * Contract (RT Payment backend, payments/nft2 module — implemented on the RT side in parallel):
 * POST /payment-api/payments/nft2/checkouts
 *   { store_name, order_ref, currency, amount, items: [ { name, sku, quantity, categories: [] } ],
 *     customer: { first_name }, success_url, cancel_url }
 * → 201 { checkout_id, plan_url, pay_url }
 *   plan_url: Form and Function plan page with a signed, single-use token (categories included).
 *   pay_url:  the RT payment page. The plugin always sends the shopper here (plan_url is not used:
 *             plans are delivered after payment, founder 25 Nov).
 */
class RTFFP_API {
	private $key;
	private $secret;
	public $mode;

	/** RT's card minimum (US dollars). Below this RT's pay page says "This link can't be paid". */
	const MIN_AMOUNT = 5.00;

	/** True when a total is under RT's card minimum. */
	public static function below_minimum($amount) {
		return (float) $amount > 0 && round((float) $amount, 2) < self::MIN_AMOUNT;
	}

	/** Same plain wording as the RT NFT Checkout plugin. */
	public static function minimum_notice() {
		return __('Card payments start at $5.00. Add more to your order to pay by card.', 'rt-card-checkout-form-and-function');
	}

	public function __construct() {
		$this->mode = self::mode();
		$keys = self::keys_for($this->mode);
		$this->key = $keys['key'];
		$this->secret = $keys['secret'];
	}

	/**
	 * Is RT's Form and Function checkout switched on right now? (RT Money safety →
	 * Checkout health.) RT turns it off when its card partner stops settling
	 * orders correctly; the gateway is then hidden. One public GET, cached 60
	 * seconds per mode. Fail-open ONLY when RT cannot be reached or answers
	 * nonsense, with a log line; that answer is cached for 60 seconds too.
	 */
	public static function gateway_on() {
		$mode = self::mode();
		$key = 'rtffp_gateway_status_' . $mode;
		$cached = get_transient($key);
		if (is_array($cached) && array_key_exists('available', $cached)) {
			return (bool) $cached['available'];
		}
		$response = wp_remote_get(rtffp_api_base() . '/payment-api/reconciliation/gateway-status?mode=' . $mode, array('timeout' => 3, 'redirection' => 0));
		$code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
		$data = $code === 200 ? json_decode((string) wp_remote_retrieve_body($response), true) : null;
		$entry = is_array($data) ? ($data['gateways']['nft_checkout_2'] ?? null) : null;
		if (!is_array($entry) || !array_key_exists('available', $entry)) {
			// At most once a minute (cached). WooCommerce > Status > Logs.
			if (function_exists('wc_get_logger')) { wc_get_logger()->warning('RT checkout status could not be read (HTTP ' . $code . '); the payment option stays shown.', array('source' => 'rt-card-checkout-form-and-function')); }
			set_transient($key, array('available' => true, 'unreachable' => true), 60);
			return true;
		}
		$available = true === $entry['available'];
		set_transient($key, array('available' => $available), 60);
		return $available;
	}

	/** 'sandbox' or 'live', from the gateway's Sandbox mode box. */
	public static function mode() {
		$gateway = get_option('woocommerce_' . RTFFP_GATEWAY_ID . '_settings', array());
		$on = $gateway['rtffp_sandbox_mode'] ?? get_option('rtffp_sandbox_mode', false);
		return in_array($on, array(true, 1, '1', 'yes'), true) ? 'sandbox' : 'live';
	}

	/**
	 * The key pair for a mode. Keys live in the gateway settings
	 * (WooCommerce -> Payments); the plugin's own settings page is the
	 * fallback for the live pair.
	 */
	public static function keys_for($mode) {
		$gateway = get_option('woocommerce_' . RTFFP_GATEWAY_ID . '_settings', array());
		if ($mode === 'sandbox') {
			return array('key' => trim((string) ($gateway['rtffp_sandbox_key'] ?? '')), 'secret' => trim((string) ($gateway['rtffp_sandbox_secret'] ?? '')));
		}
		return array(
			'key'    => trim((string) (($gateway['rtffp_api_key'] ?? '') ?: get_option('rtffp_api_key', ''))),
			'secret' => trim((string) (($gateway['rtffp_api_secret'] ?? '') ?: get_option('rtffp_api_secret', ''))),
		);
	}

	/**
	 * The billing details the store collected, in RT's shape. Phone: national
	 * digits plus the dial code ("+1"), the same rule NFT Checkout and the bank
	 * plugin use; left out when it cannot be read.
	 */
	public static function customer(WC_Order $order) {
		$clean = function ($v, $max) { return mb_substr(trim(wp_strip_all_tags((string) $v)), 0, $max); };
		$country = strtoupper($clean($order->get_billing_country(), 2));
		$dial = '';
		if ($country !== '' && function_exists('WC') && WC()->countries) {
			$code = WC()->countries->get_country_calling_code($country);
			$code = is_array($code) ? (string) reset($code) : (string) $code;
			$dial = preg_match('/^\+?([0-9]{1,4})$/', $code, $m) ? '+' . $m[1] : '';
		}
		$phone = self::national_phone((string) $order->get_billing_phone(), $dial);
		$email = sanitize_email((string) $order->get_billing_email());
		$customer = array(
			'first_name'        => $clean($order->get_billing_first_name(), 60),
			'last_name'         => $clean($order->get_billing_last_name(), 60),
			'email'             => is_email($email) ? $email : '',
			'phone_number'      => ($phone !== '' && $dial !== '') ? $phone : '',
			'country_code'      => ($phone !== '' && $dial !== '') ? $dial : '',
			'billing_address_1' => $clean($order->get_billing_address_1(), 191),
			'billing_address_2' => $clean($order->get_billing_address_2(), 191),
			'billing_city'      => $clean($order->get_billing_city(), 100),
			'billing_state'     => $clean($order->get_billing_state(), 100),
			'billing_postcode'  => $clean($order->get_billing_postcode(), 20),
			'billing_country'   => preg_match('/^[A-Z]{2}$/', $country) ? $country : '',
		);
		if ($customer['first_name'] === '') { $customer['first_name'] = 'Customer'; }
		return $customer;
	}

	/** Digits only, the dial code and leading zeros removed (as NFT Checkout's rtnfch_normalize_phone). */
	public static function national_phone($phone, $dial) {
		$digits = preg_replace('/[^0-9]/', '', $phone);
		$code = preg_replace('/[^0-9]/', '', (string) $dial);
		if ($code !== '' && strlen($digits) > strlen($code) && strpos($digits, $code) === 0 && (strpos(trim($phone), '+') === 0 || strlen($digits) > 10)) {
			$digits = substr($digits, strlen($code));
		}
		$digits = ltrim($digits, '0');
		return strlen($digits) >= 6 && strlen($digits) <= 15 ? $digits : '';
	}

	/** 8 hex: this shop's tag at RT (hash of its home URL), so order numbers never collide across shops. */
	public static function store_ref() {
		return substr(hash('sha256', rtrim(home_url(), '/')), 0, 8);
	}

	/** The proof /voucher/send requires: HMAC-SHA256 of "<timestamp>.<raw body>". The secret never travels. */
	public static function signed_headers($key, $secret, $raw) {
		$timestamp = (string) time();
		return array(
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
			'Authorization' => 'Bearer ' . $key,
			'X-Timestamp'   => $timestamp,
			'X-Signature'   => hash_hmac('sha256', $timestamp . '.' . $raw, $secret),
		);
	}

	/** The add-on's lines when they are well formed and add up exactly like the original lines, else the original. */
	public static function checked_items(array $items, $order) {
		try {
			$new = apply_filters('rtffp_checkout_items', $items, $order);
		} catch (\Throwable $e) {
			$new = null;
		}
		$cents = function ($list) {
			if (!is_array($list) || $list === array()) { return null; }
			$sum = 0; $negative = 0;
			foreach ($list as $i) {
				if (!is_array($i) || !isset($i['name'], $i['line_total'], $i['quantity']) || !is_string($i['name']) || $i['name'] === '' || !is_numeric($i['line_total']) || (int) $i['quantity'] < 1) { return null; }
				$c = (int) round((float) $i['line_total'] * 100);
				$sum += $c;
				if ($c < 0) { $negative += $c; }
			}
			return array($sum, $negative);
		};
		$before = $cents($items);
		$after = $cents($new);
		if ($after === null || $before === null || $after[0] !== $before[0] || $after[1] < $before[1]) {
			if ($new !== $items && function_exists('wc_get_logger')) { wc_get_logger()->warning('rtffp_checkout_items changed the order lines so they no longer add up; the original lines were sent.', array('source' => 'rt-card-checkout-form-and-function')); }
			return $items;
		}
		return $new;
	}

	public function create_checkout(WC_Order $order) {
		$items = array();
		foreach ($order->get_items() as $line) {
			$product = $line->get_product();
			$items[] = array(
				'name'     => $line->get_name(),
				'sku'      => $product ? (string) $product->get_sku() : '',
				'quantity' => $line->get_quantity(),
				// What this line costs (after discounts, before tax). RT shows it on the pay page.
				'line_total' => wc_format_decimal($line->get_total(), 2),
				// Merchant taxonomy drives coaching-track selection on the plan
				// page: NAMES, not term ids — the plan site has no term table.
				'categories' => $product ? array_values(array_map(function ($n) { return html_entity_decode($n, ENT_QUOTES, 'UTF-8'); }, array_filter((array) wp_get_post_terms($line->get_product_id(), 'product_cat', array('fields' => 'names')), 'is_string'))) : array(),
			);
		}
		// Lines + shipping + tax + fees must equal the total to the cent (RT checks it).
		$lines = 0.0;
		foreach ($items as $item) { $lines += (float) $item['line_total']; }
		// Every fee is its own line, so the pay page lists everything the order
		// has: the $0 "Coaching plan: ..." line, and a discount added as a fee
		// as a "Discount" line below zero (RT accepts it while the lines add up).
		$fees = 0.0;
		foreach ($order->get_fees() as $fee) {
			$fee_total = round((float) $fee->get_total(), 2);
			$items[] = array(
				'name'       => $fee_total < 0 ? 'Discount' : mb_substr(wp_strip_all_tags($fee->get_name()), 0, 120),
				'sku'        => '',
				'quantity'   => 1,
				'line_total' => wc_format_decimal($fee_total, 2),
				'categories' => array(),
			);
			$lines += $fee_total;
		}
		// Add-ons (Form and Function coaching plans) may regroup the lines, e.g. one
		// paid coaching line plus the products at $0.00. The result is used only when
		// it is well formed and adds up to the SAME total to the cent; else the lines
		// above go to RT unchanged.
		$items = self::checked_items($items, $order);
		$lines = 0.0;
		foreach ($items as $item) { $lines += (float) $item['line_total']; }
		$shipping = round((float) $order->get_shipping_total(), 2);
		$tax = round((float) $order->get_total_tax(), 2);
		$fees = round($fees, 2);
		$rest = round((float) $order->get_total() - $lines - $shipping - $tax - $fees, 2);
		if (abs($rest) <= 0.05) { $tax = round($tax + $rest, 2); } // cent rounding inside tax only
		$body = array(
			'is_sandbox'  => $this->mode === 'sandbox',
			'store_name'  => get_bloginfo('name'),
			'order_ref'   => (string) $order->get_id(),
			// Shop tag: one RT business can run several shops whose order numbers repeat.
			'store_ref'   => self::store_ref(),
			'currency'    => $order->get_currency(),
			'amount'      => wc_format_decimal($order->get_total(), 2),
			'items'       => $items,
			'shipping_total' => wc_format_decimal($shipping, 2),
			'tax_total'   => wc_format_decimal(max(0, $tax), 2),
			'fee_total'   => wc_format_decimal(max(0, $fees), 2),
			// The buyer's details, so the pay page opens filled in (payment-backend #799).
			'customer'    => self::customer($order),
			// RT sends the shopper back here AND posts its signed status here.
			'success_url' => RTFFP_Payments::return_url($order),
			'cancel_url'  => $order->get_cancel_order_url_raw(),
		);

		$raw = (string) wp_json_encode($body);
		$response = wp_remote_post(rtffp_api_base() . '/payment-api/payments/nft2/checkouts', array(
			'timeout' => 20,
			'headers' => self::signed_headers($this->key, $this->secret, $raw),
			'body'    => $raw,
		));

		if (is_wp_error($response)) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code($response);
		$data = json_decode(wp_remote_retrieve_body($response), true);
		if ($status !== 201 || empty($data['checkout_id'])) {
			// The reason goes to the order note for the merchant; the shopper sees one plain sentence.
			$detail = isset($data['detail']) ? sanitize_text_field($data['detail']) : '';
			return new WP_Error('rtffp_create_failed', 'HTTP ' . $status . ($detail !== '' ? ': ' . $detail : ''), array('status' => $status));
		}
		return $data;
	}
}
