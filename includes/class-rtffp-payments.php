<?php
if (!defined('ABSPATH')) { exit; }

/**
 * How an NFT Checkout 2 order learns it was paid.
 *
 * One endpoint, /wp-json/rtffp/v1/return (older orders: /wp-json/nft-checkout-2/v1/return), is the success_url the
 * plugin gives RT. RT uses it twice:
 *
 * POST - RT's signed status webhook (X-Signature = hex HMAC-SHA256 of
 *        "<X-Timestamp>.<raw body>" with this store's secret key for the mode
 *        the order was raised in). Accepted only for an order paid with THIS
 *        gateway whose stored RT checkout id, exact total and currency match.
 * GET  - the shopper's browser coming back. Nothing in the query string moves
 *        the order: it may only ask RT (one signed, capped lookup) and then
 *        send the shopper to the right page.
 *
 * Every change goes through apply_status() under a per-order lock, so a
 * double webhook, a reload or a webhook racing the browser completes the
 * order once.
 */
class RTFFP_Payments {
	const REST_NAMESPACE   = 'rtffp/v1';
	const LEGACY_NAMESPACE = 'nft-checkout-2/v1'; // return URL given to RT by versions before 1.0.0
	const REST_ROUTE       = '/return';
	const MAX_SKEW         = 300;   // webhook timestamp window, seconds
	const REPLAY_TTL       = 900;   // a seen signature is refused for this long
	const LOOKUP_GAP       = 10;    // at most one RT lookup per order per 10 s
	const LOOKUP_MAX       = 30;    // and at most 30 lookups per order, ever
	const LOCK_TTL         = 30;    // a lock older than this is stale

	public static function init() {
		add_action('rest_api_init', array(__CLASS__, 'register_routes'));
		add_action('woocommerce_before_order_object_save', array(__CLASS__, 'release_on_switch'));
		add_action('woocommerce_thankyou_' . RTFFP_GATEWAY_ID, array(__CLASS__, 'thankyou'), 5);
	}

	public static function register_routes() {
		// Public on purpose: RT's signed status calls and the shopper's return land here.
		// handle() verifies the HMAC signature or the order key before anything changes.
		foreach (array(self::REST_NAMESPACE, self::LEGACY_NAMESPACE) as $namespace) {
			register_rest_route($namespace, self::REST_ROUTE, array(
				'methods'             => array('GET', 'POST'),
				'callback'            => array(__CLASS__, 'handle'),
				'permission_callback' => '__return_true',
			));
		}
	}

	/**
	 * Order data this plugin stored. Versions before 1.0.0 used the _nc2_ keys;
	 * an order started then is still read, so it completes once.
	 */
	public static function meta($order, $key) {
		$value = $order->get_meta('_rtffp_' . $key);
		return ($value === '' || $value === null) ? $order->get_meta('_nc2_' . $key) : $value;
	}

	/** The success_url for an order: this endpoint, naming the order and its key. */
	public static function return_url(WC_Order $order) {
		return add_query_arg(
			array('order_id' => $order->get_id(), 'key' => $order->get_order_key()),
			rest_url(self::REST_NAMESPACE . self::REST_ROUTE)
		);
	}

	public static function is_own_order($order) {
		return $order instanceof WC_Order
			&& $order->get_payment_method() === RTFFP_GATEWAY_ID
			&& (string) self::meta($order, 'checkout_id') !== '';
	}

	public static function handle(WP_REST_Request $request) {
		if (strtoupper((string) $request->get_method()) === 'GET') {
			return self::handle_return($request);
		}
		return self::handle_webhook($request);
	}

	// ------------------------------------------------------------------ GET

	private static function handle_return(WP_REST_Request $request) {
		$order_id = absint($request->get_param('order_id'));
		$key      = sanitize_text_field((string) $request->get_param('key'));
		$order    = $order_id ? wc_get_order($order_id) : false;
		if (!self::is_own_order($order) || $key === '' || !hash_equals($order->get_order_key(), $key)) {
			return new WP_REST_Response(array('message' => 'Invalid request'), 403);
		}
		if (!$order->is_paid()) {
			self::lookup($order);
			$order = wc_get_order($order_id);
		}
		$target = $order->has_status(array('failed', 'cancelled'))
			? $order->get_checkout_payment_url()
			: $order->get_checkout_order_received_url();
		wp_safe_redirect($target);
		exit;
	}

	// ------------------------------------------------------------------ POST

	private static function handle_webhook(WP_REST_Request $request) {
		$raw  = (string) $request->get_body();
		$data = json_decode($raw, true);
		if (!is_array($data)) {
			return new WP_REST_Response(array('message' => 'Invalid payload'), 400);
		}
		$order_id = is_numeric($data['order_id'] ?? null) ? (int) $data['order_id'] : 0;
		$order    = $order_id > 0 ? wc_get_order($order_id) : false;
		// An order this plugin never raised an RT checkout for: refused before
		// anything else is read, so it can never be touched.
		if (!$order instanceof WC_Order || (string) self::meta($order, 'checkout_id') === '') {
			return new WP_REST_Response(array('message' => 'Authentication failed.'), 401);
		}

		$secret = self::secret_for((string) self::meta($order, 'mode'));
		$sig    = strtolower(trim((string) $request->get_header('x-signature')));
		$ts     = trim((string) $request->get_header('x-timestamp'));
		if ($secret === '' || $sig === '' || !ctype_digit($ts) || strlen($ts) > 12
			|| abs(time() - (int) $ts) > self::MAX_SKEW
			|| !hash_equals(hash_hmac('sha256', $ts . '.' . $raw, $secret), $sig)) {
			return new WP_REST_Response(array('message' => 'Authentication failed.'), 401);
		}
		$replay = 'rtffp_wh_' . substr(hash('sha256', $order_id . '|' . $sig), 0, 40);
		if (get_transient($replay) !== false) {
			return new WP_REST_Response(array('message' => 'Duplicate delivery ignored.'), 200);
		}

		// The shopper switched this order to another payment method. A late
		// report about our payment never changes it: the merchant gets one note
		// if it was paid, and RT gets a 200 so it stops retrying.
		if ($order->get_payment_method() !== RTFFP_GATEWAY_ID) {
			if (self::pay_uuid($data['pay_id'] ?? '') !== (string) self::meta($order, 'checkout_id')) {
				return new WP_REST_Response(array('message' => 'Payment id does not match the order.'), 400);
			}
			if (strtolower((string) ($data['order_status'] ?? '')) === 'success'
				&& self::meta($order, 'late_paid_noted') !== 'yes') {
				$order->update_meta_data('_rtffp_late_paid_noted', 'yes');
				$order->add_order_note(__('The customer also paid this order by card (RTapp Coaching Payments for WooCommerce) after switching to another payment method. The order was not changed. Refund the extra payment in your RT account.', 'rt-card-checkout-form-and-function'));
				$order->save();
			}
			set_transient($replay, 1, self::REPLAY_TTL);
			return new WP_REST_Response(array('success' => true, 'result' => 'other_payment_method'), 200);
		}
		$mismatch = self::mismatch($order, $data);
		if ($mismatch !== '') {
			return new WP_REST_Response(array('message' => $mismatch), 400);
		}
		$result = self::apply_status($order_id, (string) ($data['order_status'] ?? ''), self::pay_uuid($data['pay_id'] ?? ''));
		if ($result === 'locked') {
			return new WP_REST_Response(array('message' => 'Order busy, retry.'), 423);
		}
		set_transient($replay, 1, self::REPLAY_TTL);
		return new WP_REST_Response(array('success' => true, 'result' => $result), 200);
	}

	/** '' when the RT answer is about this order's own payment, else why not. */
	private static function mismatch(WC_Order $order, array $data) {
		if (self::pay_uuid($data['pay_id'] ?? '') !== (string) self::meta($order, 'checkout_id')) {
			return 'Payment id does not match the order.';
		}
		if (isset($data['mode']) && (string) $data['mode'] !== (string) self::meta($order, 'mode')) {
			return 'Mode does not match the order.';
		}
		if (number_format((float) ($data['amount'] ?? -1), 2, '.', '') !== number_format((float) $order->get_total(), 2, '.', '')) {
			return 'Amount does not match the order.';
		}
		if (strtoupper((string) ($data['curr_code'] ?? '')) !== strtoupper($order->get_currency())) {
			return 'Currency does not match the order.';
		}
		return '';
	}

	/** RT sends the payment id as base64(uuid); the plugin stores the uuid. */
	private static function pay_uuid($pay_id) {
		$pay_id = trim((string) $pay_id);
		$decoded = base64_decode($pay_id, true);
		return ($decoded !== false && preg_match('/^[0-9a-f-]{36}$/i', $decoded)) ? strtolower($decoded) : strtolower($pay_id);
	}

	// ------------------------------------------------------------------ state

	/**
	 * Move the order for one RT status, once. Returns what happened:
	 * paid | already_paid | failed | cancelled | ignored | locked.
	 */
	public static function apply_status($order_id, $status, $pay_uuid) {
		$lock = 'rtffp_lock_' . (int) $order_id;
		if (!add_option($lock, time(), '', 'no')) {
			if ((int) get_option($lock) > time() - self::LOCK_TTL) {
				return 'locked';
			}
			update_option($lock, time(), 'no'); // stale lock from a crashed request
		}
		try {
			$order = wc_get_order($order_id); // fresh read after the lock
			if (!self::is_own_order($order)) {
				return 'ignored';
			}
			$status = strtolower(trim($status));
			if ($order->is_paid()) {
				if ($status === 'success' && $pay_uuid !== (string) self::meta($order, 'checkout_id')) {
					$order->add_order_note(__('RT reported a second paid payment for this order. The order was not changed. Refund the extra payment in your RT account.', 'rt-card-checkout-form-and-function'));
				}
				return 'already_paid';
			}
			if ($status === 'success') {
				$order->payment_complete($pay_uuid);
				$order->add_order_note(__('Paid by card through RT.', 'rt-card-checkout-form-and-function'));
				/*
				 * Fires exactly once per order, after it is paid (inside the
				 * order lock). Add-ons such as coaching plans deliver here --
				 * never before payment. Args: order id, RT checkout id.
				 * (Before 1.0.0 this hook was nft_checkout_2_order_paid.)
				 */
				do_action('rtffp_order_paid', (int) $order_id, (string) self::meta($order, 'checkout_id'));
				return 'paid';
			}
			if ($status === 'failed' && $order->has_status('pending')) {
				$order->update_status('failed', __('The card payment did not go through.', 'rt-card-checkout-form-and-function'));
				return 'failed';
			}
			if (in_array($status, array('canceled', 'cancelled', 'expired'), true) && $order->has_status(array('pending', 'failed'))) {
				$order->update_status('cancelled', __('The payment link was cancelled or expired before payment.', 'rt-card-checkout-form-and-function'));
				return 'cancelled';
			}
			return 'ignored';
		} finally {
			delete_option($lock);
		}
	}

	/**
	 * Ask RT once for the order's payment status (signed /update-txn-status).
	 * Capped: one call per LOOKUP_GAP seconds and LOOKUP_MAX calls per order.
	 */
	public static function lookup(WC_Order $order) {
		$gap = 'rtffp_lk_' . $order->get_id();
		$count = (int) self::meta($order, 'lookups');
		if (get_transient($gap) !== false || $count >= self::LOOKUP_MAX) {
			return 'capped';
		}
		set_transient($gap, 1, self::LOOKUP_GAP);
		$order->update_meta_data('_rtffp_lookups', $count + 1);
		$order->save();

		$mode = (string) self::meta($order, 'mode');
		$keys = RTFFP_API::keys_for($mode);
		$raw  = (string) wp_json_encode(array(
			'order_id'      => (string) $order->get_id(),
			'payment_token' => base64_encode((string) self::meta($order, 'checkout_id')),
			'store_ref'     => RTFFP_API::store_ref(),
			'is_sandbox'    => $mode === 'sandbox' ? 1 : 0,
		));
		$response = wp_remote_post(rtffp_api_base() . '/payment-api/update-txn-status', array(
			'timeout' => 8,
			'headers' => RTFFP_API::signed_headers($keys['key'], $keys['secret'], $raw),
			'body'    => $raw,
		));
		if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
			return 'unavailable';
		}
		$data = json_decode((string) wp_remote_retrieve_body($response), true);
		if (!is_array($data) || empty($data['status'])) {
			return 'unavailable';
		}
		$data['order_id'] = $order->get_id();
		if (self::mismatch($order, $data) !== '') {
			return 'mismatch';
		}
		$map = array('success' => 'success', 'failed' => 'failed', 'canceled' => 'canceled', 'expired' => 'expired');
		$word = !empty($data['settled']) ? 'success' : ($map[strtolower((string) ($data['payment_status'] ?? ''))] ?? '');
		return $word === '' ? 'open' : self::apply_status($order->get_id(), $word, self::pay_uuid($data['pay_id'] ?? ''));
	}

	/**
	 * The order left this gateway unpaid (the shopper went back and chose
	 * another method, or an admin changed it): cancel our RT link once so it
	 * cannot be paid as well. Runs inside the order's save: never saves again.
	 */
	public static function release_on_switch($order) {
		if (!$order instanceof WC_Order || !$order->get_id()) {
			return;
		}
		$changes = $order->get_changes();
		$before  = (string) ($order->get_data()['payment_method'] ?? '');
		if (!array_key_exists('payment_method', $changes) || $before !== RTFFP_GATEWAY_ID
			|| (string) $changes['payment_method'] === RTFFP_GATEWAY_ID) {
			return;
		}
		$uuid = (string) self::meta($order, 'checkout_id');
		if ($uuid === '' || $uuid === (string) self::meta($order, 'released_id') || $order->is_paid()) {
			return;
		}
		$mode = (string) self::meta($order, 'mode');
		$keys = RTFFP_API::keys_for($mode);
		if ($keys['secret'] === '') {
			return;
		}
		$raw = (string) wp_json_encode(array(
			'order_id'   => (int) $order->get_id(),
			'order_uuid' => base64_encode($uuid),
			'status'     => 'canceled',
			'is_sandbox' => $mode === 'sandbox' ? 1 : 0,
		));
		$response = wp_remote_post(rtffp_api_base() . '/payment-api/cancel-order-link', array(
			'timeout' => 15,
			'headers' => RTFFP_API::signed_headers($keys['key'], $keys['secret'], $raw),
			'body'    => $raw,
		));
		$decoded = is_wp_error($response) ? null : json_decode((string) wp_remote_retrieve_body($response), true);
		$code    = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
		if ($code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['status'])) {
			$order->update_meta_data('_rtffp_released_id', $uuid); // saved with this order save
			$order->add_order_note(__('The customer chose another payment method, so their unpaid card payment link was cancelled.', 'rt-card-checkout-form-and-function'));
			return;
		}
		$order->add_order_note(__('The customer chose another payment method, but RT could not cancel their card payment link. If they already paid with it, you will get a note and can refund it in your RT account.', 'rt-card-checkout-form-and-function'));
	}

	public static function secret_for($mode) {
		$keys = RTFFP_API::keys_for($mode);
		return $keys['secret'];
	}

	/** Thank-you page while the payment is still being confirmed. */
	public static function thankyou($order_id) {
		$order = wc_get_order($order_id);
		if (!self::is_own_order($order)) {
			return;
		}
		if ($order->is_paid()) {
			// Paid orders only: add-ons show what the buyer got (e.g. the coaching plan).
			do_action('rtffp_thankyou_paid', $order);
			return;
		}
		self::lookup($order);
		$order = wc_get_order($order_id);
		if ($order->is_paid()) {
			do_action('rtffp_thankyou_paid', $order);
			return;
		}
		if ($order->has_status(array('failed', 'cancelled'))) {
			return;
		}
		$tries = min(20, absint($_GET['rtffp_try'] ?? 0)); // phpcs:ignore WordPress.Security.NonceVerification
		echo '<p class="rtffp-confirming">' . esc_html__('We are checking your payment. Please do not pay again. This page updates by itself, and your order is safe.', 'rt-card-checkout-form-and-function') . '</p>';
		if ($tries < 20) {
			$next = add_query_arg('rtffp_try', $tries + 1, $order->get_checkout_order_received_url());
			echo '<meta http-equiv="refresh" content="15;url=' . esc_url($next) . '">';
		}
	}
}
