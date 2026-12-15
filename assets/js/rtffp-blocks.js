// Registers the RTapp Coaching Payments for WooCommerce (internal: NFT Checkout 2) gateway label for the WooCommerce block checkout.
( function ( window ) {
	var wc = window.wc || {};
	var registry = wc.wcBlocksRegistry;
	if ( ! registry || ! registry.registerPaymentMethod ) {
		return;
	}
	// WooCommerce exposes the settings helper as wc.wcSettings (not window.wcSettings).
	var wcs = wc.wcSettings || window.wcSettings || {};
	var settings = wcs.getPaymentMethodData ? wcs.getPaymentMethodData( 'nft_checkout_2', {} ) : {};
	var label = ( settings && settings.title ) || 'Form and Function payments';
	var desc = ( settings && settings.description ) || '';
	var el = window.wp.element.createElement;
	// Under RT's card minimum: show why, instead of a payment that cannot be paid.
	function content( props ) {
		var total = props && props.billing && props.billing.cartTotal ? props.billing.cartTotal.value : null;
		var under = total !== null && total > 0 && total < ( settings.minimum_cents || 500 );
		return el( 'div', under ? { role: 'alert' } : null, under ? settings.minimum_notice : desc );
	}
	registry.registerPaymentMethod( {
		name: 'nft_checkout_2',
		label: window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities( label ) : label,
		content: el( content ),
		edit: window.wp.element.createElement( 'div', null, desc ),
		canMakePayment: function () { return true; },
		ariaLabel: label,
		supports: { features: ( settings && settings.supports ) || [ 'products' ] }
	} );
} )( window );
