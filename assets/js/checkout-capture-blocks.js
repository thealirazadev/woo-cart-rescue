/* Guest email + consent capture on the WooCommerce Checkout block. */
( function () {
	'use strict';

	var cfg = window.wcrCapture || {};
	var data = window.wp && window.wp.data;

	if ( ! cfg.ajaxUrl || ! cfg.nonce || ! cfg.fieldId || ! data || 'function' !== typeof data.subscribe ) {
		return;
	}

	// The Checkout block is a React app, so its fields are read from the
	// WooCommerce data stores rather than from the DOM.
	var blocksData = ( window.wc && window.wc.wcBlocksData ) || {};
	var CART_STORE = blocksData.CART_STORE_KEY || 'wc/store/cart';
	var CHECKOUT_STORE = blocksData.CHECKOUT_STORE_KEY || 'wc/store/checkout';

	// Wait for typing to settle so a half-typed address is never posted.
	var SETTLE_MS = 800;

	var lastSent = '';
	var lastSeen = '';
	var lastTicked = false;
	var timer = null;

	function looksLikeEmail( value ) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( value );
	}

	/**
	 * Whether the consent box is ticked right now.
	 */
	function isTicked() {
		var checkout;

		try {
			checkout = data.select( CHECKOUT_STORE );
		} catch ( e ) {
			return false;
		}

		if ( ! checkout || 'function' !== typeof checkout.getAdditionalFields ) {
			return false;
		}

		return true === ( checkout.getAdditionalFields() || {} )[ cfg.fieldId ];
	}

	/**
	 * Withdraws consent: the server removes the cart saved under it.
	 */
	function withdraw() {
		lastSent = '';

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'action=wcr_withdraw_guest&nonce=' + encodeURIComponent( cfg.nonce )
		} ).catch( function () {} );
	}

	/**
	 * Returns the lower-cased email when the shopper has ticked the consent box
	 * and typed a plausible address, otherwise an empty string.
	 */
	function consentedEmail() {
		var cart;
		var checkout;

		try {
			cart = data.select( CART_STORE );
			checkout = data.select( CHECKOUT_STORE );
		} catch ( e ) {
			return '';
		}

		if ( ! cart || ! checkout || 'function' !== typeof cart.getCustomerData || 'function' !== typeof checkout.getAdditionalFields ) {
			return '';
		}

		var fields = checkout.getAdditionalFields() || {};

		// Only an explicit tick counts; the box is unchecked by default.
		if ( true !== fields[ cfg.fieldId ] ) {
			return '';
		}

		var customer = cart.getCustomerData() || {};
		var billing = customer.billingAddress || {};
		var email = String( billing.email || '' ).trim();

		return looksLikeEmail( email ) ? email : '';
	}

	function send() {
		timer = null;

		var email = consentedEmail();

		if ( '' === email || email.toLowerCase() === lastSent ) {
			return;
		}

		lastSent = email.toLowerCase();

		var body = 'action=wcr_capture_guest' +
			'&nonce=' + encodeURIComponent( cfg.nonce ) +
			'&email=' + encodeURIComponent( email ) +
			'&consent=1';

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				lastSent = '';
			}
		} ).catch( function () {
			// Allow a retry on the next change if the request failed.
			lastSent = '';
		} );
	}

	// subscribe() fires on every store change, so only react when the
	// consented email actually changes.
	data.subscribe( function () {
		var ticked = isTicked();

		// Only a tick being removed withdraws; an untouched box never does.
		if ( lastTicked && ! ticked ) {
			if ( timer ) {
				window.clearTimeout( timer );
				timer = null;
			}

			withdraw();
		}

		lastTicked = ticked;

		var current = consentedEmail().toLowerCase();

		if ( current === lastSeen ) {
			return;
		}

		lastSeen = current;

		if ( timer ) {
			window.clearTimeout( timer );
			timer = null;
		}

		if ( '' !== current && current !== lastSent ) {
			timer = window.setTimeout( send, SETTLE_MS );
		}
	} );
}() );
