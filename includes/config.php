<?php
if (!defined('ABSPATH')) { exit; }

if (!function_exists('rtffp_api_base')) {
	/**
	 * Where this plugin talks to RT. Production is https://app.rt.app.
	 * A test store may save another https address on rt.app (for example RT's
	 * test service). Anything else, and the bare website https://rt.app (which
	 * older versions used as the default and which has no payment API), falls
	 * back to production, so keys are never sent outside RT.
	 */
	function rtffp_api_base() {
		$base  = (string) get_option('rtffp_api_base', RTFFP_DEFAULT_API_BASE);
		$parts = wp_parse_url(trim($base));
		$host  = strtolower((string) ($parts['host'] ?? ''));
		$ok    = ($parts['scheme'] ?? '') === 'https'
			&& $host !== 'rt.app'
			&& substr($host, -7) === '.rt.app'
			&& empty($parts['port']) && empty($parts['user']) && empty($parts['pass']);
		return $ok ? 'https://' . $host : RTFFP_DEFAULT_API_BASE;
	}
}
