<?php
/**
 * Connect with RT for Form and Function Payments: one click saves the
 * business's key pair. class-rtffp-connect.php is generated from the RT
 * template (payment repo integrations/wordpress/connect); do not edit it here.
 */
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-rtffp-connect.php';

function rtffp_connect_option() {
	return 'woocommerce_' . RTFFP_GATEWAY_ID . '_settings';
}

/** Sandbox mode on (the default) = test keys. */
function rtffp_connect_mode() {
	$settings = get_option(rtffp_connect_option(), array());
	$on = is_array($settings) ? ($settings['rtffp_sandbox_mode'] ?? 'yes') : 'yes';
	return 'no' === $on ? 'live' : 'test';
}

/** The RT site: the one this plugin already talks to (rt.app is served by app.rt.app). */
function rtffp_connect_origin() {
	$base = rtffp_api_base();
	return 'rt.app' === (string) wp_parse_url($base, PHP_URL_HOST) ? 'https://app.rt.app' : $base;
}

/** @return true|string */
function rtffp_connect_save(array $answer) {
	$public = sanitize_text_field((string) ($answer['public_key'] ?? ''));
	$secret = sanitize_text_field((string) ($answer['secret_key'] ?? ''));
	if (strpos($public, 'dpk.') !== 0 || strpos($secret, 'dsk.') !== 0) {
		return __('RT sent keys this plugin does not recognise. Update the plugin, then connect again.', 'rt-card-checkout-form-and-function');
	}
	$settings = get_option(rtffp_connect_option(), array());
	$settings = is_array($settings) ? $settings : array();
	if ('live' === ($answer['mode'] ?? '')) {
		$settings['rtffp_api_key'] = $public;
		$settings['rtffp_api_secret'] = $secret;
	} else {
		$settings['rtffp_sandbox_key'] = $public;
		$settings['rtffp_sandbox_secret'] = $secret;
	}
	update_option(rtffp_connect_option(), $settings);
	return true;
}

function rtffp_connect_forget($mode) {
	$settings = get_option(rtffp_connect_option(), array());
	if (!is_array($settings)) {
		return;
	}
	$pair = 'live' === $mode ? array('rtffp_api_key', 'rtffp_api_secret') : array('rtffp_sandbox_key', 'rtffp_sandbox_secret');
	foreach ($pair as $field) {
		$settings[$field] = '';
	}
	update_option(rtffp_connect_option(), $settings);
}

$GLOBALS['rtffp_connect'] = new RTFFP_Connect(array(
	'plugin'  => 'ff',
	'section' => RTFFP_GATEWAY_ID,
	'mode'    => 'rtffp_connect_mode',
	'origin'  => 'rtffp_connect_origin',
	'save'    => 'rtffp_connect_save',
	'forget'  => 'rtffp_connect_forget',
));
