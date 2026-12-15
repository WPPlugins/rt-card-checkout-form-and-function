<?php
/**
 * Plugin Name:       RTapp Coaching Payments for WooCommerce
 * Plugin URI:        https://rt.app/developers
 * Description:       Card checkout for WooCommerce. Buyers pay by card on a secure payment page, and the order shows the real products they bought. A Form and Function coaching plan is sent after payment.
 * Version:           1.0.5
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            RT.app
 * Author URI:        https://rt.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires Plugins:  woocommerce
 * Text Domain:       rt-card-checkout-form-and-function
 *
 * Internal name: NFT Checkout 2. Prefix rtffp; the gateway id stays nft_checkout_2.
 */

if (!defined('ABSPATH')) { exit; }

define('RTFFP_VERSION', '1.0.5');
define('RTFFP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('RTFFP_PLUGIN_FILE', __FILE__);
define('RTFFP_GATEWAY_ID', 'nft_checkout_2');
// Founder 26 Nov: name the store's payments plainly and say which methods work.
define('RTFFP_DEFAULT_TITLE', 'Form and Function payments');
define('RTFFP_DEFAULT_SUBTITLE', 'Your coaching package, with your items to redeem. Next you pay by card, Apple Pay, Google Pay or Cash App on a secure page.');
// Titles earlier versions saved as the default; replaced once on upgrade. Only these
// exact values: an empty subtitle may be the merchant's choice and is kept.
define('RTFFP_OLD_DEFAULT_TITLES', array('NFT Checkout 2', 'NFT Checkout 2 — Coaching First', 'Card or crypto checkout', 'Pay by card'));
define('RTFFP_OLD_DEFAULT_SUBTITLES', array('Visa or Mastercard credit or debit card. Secure checkout.', 'Pay by card on a secure page. You come back here when it is done.', 'Secure checkout. Your coaching program and redemption code are delivered by email after payment.', 'Pay by card, Apple Pay, Google Pay or Cash App. Secure checkout.'));
define('RTFFP_DEFAULT_API_BASE', 'https://app.rt.app');

require_once RTFFP_PLUGIN_DIR . 'includes/config.php';
require_once RTFFP_PLUGIN_DIR . 'includes/class-rtffp-loader.php';
require_once RTFFP_PLUGIN_DIR . 'includes/rtffp-connect-setup.php';

// Gateway and API classes extend WooCommerce and are loaded only after it.
add_action('plugins_loaded', array('RTFFP_Loader', 'load_wc_classes'), 20);
RTFFP_Loader::init();
