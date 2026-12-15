=== RTapp Coaching Payments for WooCommerce ===
Contributors: rtapp
Tags: woocommerce, payment gateway, card payments, checkout, apple pay
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Requires Plugins: woocommerce
Stable tag: 1.0.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Card checkout for WooCommerce stores that sell Form and Function coaching packages. Buyers pay by card on RT's secure payment page.

== Description ==

RTapp Coaching Payments for WooCommerce adds a card payment option to your WooCommerce checkout for stores that sell Form and Function coaching packages.

1. The buyer chooses "Form and Function payments" at checkout (block or classic checkout).
2. They pay by card, Apple Pay, Google Pay or Cash App on RT's secure payment page, which lists every item in their order.
3. They come back to your store. The order is marked paid on its own as soon as RT confirms the payment.
4. After payment, add-ons such as the Form and Function coaching plan are delivered. Nothing is delivered before payment.

Card details are entered only on RT's payment page. They never pass through your store.

Safety built in:

* Every status message from RT is signed with your secret key, checked for the right order, amount and currency, and applied once per order, even if it arrives twice.
* If a buyer switches to another payment method, the unpaid card payment link is cancelled.
* If RT turns this checkout off for your account, the payment option is hidden automatically.

You need an RT business account (https://rt.app) to use this plugin. Press Connect with RT in the plugin settings, or copy your API keys from your RT dashboard under Developers > API keys.

== External Services ==

This plugin connects to RT's payment service, operated by RT.app at https://app.rt.app. A test store can use another RT address (for example RT's test service) in the plugin settings; addresses outside rt.app are ignored and production is used. Nothing is sent until you press Connect with RT or save your API keys, except the availability check below.

What is sent, and when:

* `/payment-api/payments/nft2/checkouts` - when a buyer places an order with this payment method. Sends the store name, order number, a short store tag (a hash of your site address), currency, order total, each item's name, SKU, quantity, line total and product category names, shipping, tax and fee totals, the buyer's name, e-mail address, phone number and billing address, the return address of your store, your public API key, and whether sandbox mode is on. The request is signed with your secret API key; the secret itself is not sent.
* `/payment-api/update-txn-status` - when a buyer returns to your store or views the order-received page before the payment is confirmed. Sends the order number, RT payment id, store tag and sandbox flag, signed with your secret key. At most once every 10 seconds and 30 times per order.
* `/payment-api/cancel-order-link` - when an unpaid order is switched to another payment method. Sends the order number, RT payment id and sandbox flag, signed with your secret key.
* `/payment-api/reconciliation/gateway-status` - when the checkout page loads, at most once a minute. Sends only "sandbox" or "live". Checks whether RT has this checkout turned on for your account.

* Connect with RT (optional): when you press Connect with RT, your browser opens https://app.rt.app/connect-store with your store's address, the page to come back to, whether the store is in test or live mode and a random check value. After you approve in your RT account, RT sends you back with a one-time code. Your server then sends that code, the secret half of the check value and your store's address to https://app.rt.app/payment-api/plugin-connect/exchange, and RT sends back this store's API keys.

RT also sends signed payment status messages to your store at `/wp-json/rtffp/v1/return`.

* Terms of Service: https://rt.app/terms/
* Privacy Policy: https://rt.app/privacy/
* All RT legal terms: https://rt.app/legal/

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Go to WooCommerce > Settings > Payments > RTapp Coaching Payments for WooCommerce.
3. Press Connect with RT and approve in your RT account, or paste your RT public and secret keys. Turn the payment method on. While testing, turn on Sandbox mode and use your sandbox key pair.
4. Your store must use https.

== Frequently Asked Questions ==

= Where do I get API keys? =

Sign in to your RT business account and open Developers > API keys. Sandbox (test) keys and live keys are both there.

= When is an order marked paid? =

As soon as RT confirms the card payment. Until then the order stays Pending payment and the buyer sees a "we are checking your payment" message.

= How do refunds work? =

Refunds are made from your RT business account, not from WooCommerce.

= Can I test without real payments? =

Yes. Turn on Sandbox mode and use your sandbox keys. No real money moves.

== Changelog ==

= 1.0.5 =
* Fixed: the default RT address is now https://app.rt.app (production). Before, a new install pointed at https://rt.app, which has no payment service. A saved address outside https rt.app is ignored.
* Text domain matches the WordPress.org address (rt-card-checkout-form-and-function), so translations load.
* Messages for store staff go to WooCommerce > Status > Logs.

= 1.0.4 =
* Add-ons for Form and Function coaching packages can regroup the order lines sent to RT. The lines are used only when they add up to the order total to the cent; otherwise the order's own lines are sent.

= 1.0.3 =
* Connect with RT: one click sets up your keys. Nothing to copy or paste.

= 1.0.2 =
* New name: RTapp Coaching Payments for WooCommerce. NFT is dropped from the name: the plugin has no NFT features. No change to how payments work.

= 1.0.1 =
* Orders under $5.00 are no longer accepted: checkout explains "Card payments start at $5.00. Add more to your order to pay by card." instead of sending buyers to a payment page that cannot be paid.

= 1.0.0 =
* First release on WordPress.org.
* All stored settings now use the plugin's own "rtffp" prefix. Settings from earlier versions are moved over automatically, and orders started with an earlier version still complete once.
* Settings are removed when the plugin is deleted.
* The settings page has fields for the sandbox key pair (sandbox mode used them, but they could not be entered).
