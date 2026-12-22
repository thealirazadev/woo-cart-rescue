<?php
/**
 * Frontend token endpoints for restore and unsubscribe.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the restore and unsubscribe query-var endpoints at template_redirect.
 */
class WCR_Endpoints {

	/**
	 * Registers the endpoint handler.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_handle' ) );
	}

	/**
	 * Routes the plugin's token endpoints.
	 *
	 * @return void
	 */
	public function maybe_handle() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-authenticated public GET endpoint; the token is the credential.
		if ( ! isset( $_GET['wcr_action'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-authenticated public GET endpoint; the token is the credential.
		$action = sanitize_key( wp_unslash( $_GET['wcr_action'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-authenticated public GET endpoint; the token is the credential.
		$token = isset( $_GET['wcr_token'] ) ? sanitize_text_field( wp_unslash( $_GET['wcr_token'] ) ) : '';

		if ( 'restore' === $action ) {
			$this->handle_restore( $token );
		} elseif ( 'unsubscribe' === $action ) {
			$this->render_unsubscribe_page( $this->process_unsubscribe( $token, $this->request_method() ), $token );
		}
	}

	/**
	 * Returns the upper-case HTTP method of the current request.
	 *
	 * @return string
	 */
	protected function request_method() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		return '' !== $method ? strtoupper( $method ) : 'GET';
	}

	/**
	 * Validates an unsubscribe token (signature only) and, on POST, suppresses the sequence.
	 *
	 * Only a POST changes state. Corporate link scanners and mail prefetchers
	 * follow every link in an email with GET, so a state-changing GET would
	 * unsubscribe shoppers who never clicked; a GET therefore only shows a
	 * confirmation form. The POST comes either from that form or from the
	 * mailbox provider's one-click unsubscribe (RFC 8058), which sends
	 * `List-Unsubscribe=One-Click` to the same URL. The token stays in the
	 * query string, so neither needs cookies or a nonce. Idempotent: repeating
	 * the POST changes nothing and shows the same page.
	 *
	 * @param string $token  Token string.
	 * @param string $method HTTP method of the request.
	 * @return string One of invalid, confirm, or done.
	 */
	public function process_unsubscribe( $token, $method ) {
		$result = WCR_Token::validate_unsubscribe( $token );

		if ( ! $result['ok'] ) {
			wcr_log( 'info', 'Unsubscribe rejected.', array( 'code' => $result['code'] ) );
			return 'invalid';
		}

		if ( 'POST' !== strtoupper( (string) $method ) ) {
			return $this->is_unsubscribed( $result['cart'] ) ? 'done' : 'confirm';
		}

		if ( $result['cart'] ) {
			$this->apply_unsubscribe( $result['cart'] );
		}

		return 'done';
	}

	/**
	 * Whether there is nothing left to unsubscribe for this cart.
	 *
	 * True when the cart is gone (purged by retention), already unsubscribed,
	 * holds no address any more (anonymized), or its address is already on the
	 * opt-out list.
	 *
	 * @param object|null $cart Cart row.
	 * @return bool
	 */
	protected function is_unsubscribed( $cart ) {
		if ( ! $cart ) {
			return true;
		}

		if ( 'unsubscribed' === $cart->status ) {
			return true;
		}

		return empty( $cart->email ) || wcr_is_opted_out( $cart->email );
	}

	/**
	 * Marks the cart unsubscribed, cancels sends, and records the opt-out hash.
	 *
	 * The cart status is set before cancelling sends so an in-flight worker's
	 * recheck sees the non-abandoned state and stops.
	 *
	 * Only an open (active or abandoned) cart changes status. A shopper often
	 * unsubscribes from an older email after buying; a recovered cart has to stay
	 * recovered, or the retention purge, which deletes every cart that is not
	 * recovered or anonymized, would erase the recovered order from the report.
	 *
	 * @param object $cart Cart row.
	 * @return void
	 */
	public function apply_unsubscribe( $cart ) {
		global $wpdb;

		$carts = wcr_table( 'carts' );
		$now   = wcr_now();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$carts} SET status = 'unsubscribed', updated_at = %s WHERE id = %d AND status IN ('active','abandoned')",
				$now,
				absint( $cart->id )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wcr_cancel_pending_sends( (int) $cart->id );

		if ( ! empty( $cart->email ) ) {
			$optouts = wcr_table( 'optouts' );
			$hash    = wcr_email_hash( $cart->email );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared; unique key makes this idempotent.
			$wpdb->query(
				$wpdb->prepare( "INSERT IGNORE INTO {$optouts} (email_hash, created_at) VALUES (%s, %s)", $hash, $now )
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		wcr_log_event( (int) $cart->id, null, 'unsubscribed' );
	}

	/**
	 * Renders the standalone unsubscribe page and exits.
	 *
	 * @param string $state One of invalid, confirm, or done.
	 * @param string $token Token string, posted back by the confirmation form.
	 * @return void
	 */
	protected function render_unsubscribe_page( $state, $token ) {
		$wcr_state       = in_array( $state, array( 'confirm', 'done' ), true ) ? $state : 'invalid';
		$wcr_valid       = 'invalid' !== $wcr_state;
		$wcr_confirm_url = ( 'confirm' === $wcr_state ) ? wcr_unsubscribe_url( $token ) : '';

		// Like the restore page, this one is per-token: keep full-page caches and
		// search engines away from the signed link and its confirmation form.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		status_header( 200 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );

		include WCR_PATH . 'templates/unsubscribe-confirmed.php';
		exit;
	}

	/**
	 * Routes a restore request: confirmation page, restore, or generic rejection.
	 *
	 * Every failure mode produces the same generic notice and a log line.
	 *
	 * @param string $token Token string.
	 * @return void
	 */
	protected function handle_restore( $token ) {
		$result = $this->process_restore( $token, $this->restore_request_method() );

		if ( 'confirm' === $result['state'] ) {
			$this->render_restore_page( $token );
			return;
		}

		if ( 'restored' !== $result['state'] ) {
			$this->reject_restore( $result['code'] );
			return;
		}

		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'We saved your cart. You can finish checking out below.', 'woo-cart-rescue' ), 'notice' );
		}

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Validates a restore token and, on POST, claims it and rebuilds the cart.
	 *
	 * Only a POST spends the single-use token. Corporate link scanners and mail
	 * prefetchers (Safe Links, Mimecast, Proofpoint) follow every link in an
	 * email with GET or HEAD before the shopper sees it; when a GET claimed the
	 * token, the scanner used it up, rebuilt the cart into its own throwaway
	 * session, reactivated the cart and logged a false restore, and the
	 * shopper's real click then failed. A GET or HEAD therefore only validates
	 * the token and asks for a confirmation that a scanner does not submit.
	 *
	 * @param string $token  Token string.
	 * @param string $method HTTP method of the request.
	 * @return array{state:string,code:string} State is one of invalid, confirm, or restored; code is log-only.
	 */
	public function process_restore( $token, $method ) {
		$result = WCR_Token::validate_restore( $token );

		if ( ! $result['ok'] ) {
			return array(
				'state' => 'invalid',
				'code'  => $result['code'],
			);
		}

		if ( 'POST' !== strtoupper( (string) $method ) ) {
			return array(
				'state' => 'confirm',
				'code'  => '',
			);
		}

		$send = $result['send'];
		$cart = $result['cart'];

		// Single-use: claim the token atomically so a second submit fails.
		global $wpdb;

		$table = wcr_table( 'sends' );
		$now   = wcr_now();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$claimed = $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET token_used_at = %s, updated_at = %s WHERE id = %d AND token_used_at IS NULL", $now, $now, (int) $send->id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $claimed ) {
			return array(
				'state' => 'invalid',
				'code'  => 'already_used',
			);
		}

		$this->rebuild_cart( $cart );
		$this->apply_recovery_coupon( $send );
		$this->mark_cart_active( (int) $cart->id );
		$this->set_attribution_session( (int) $cart->id, (int) $send->id );

		wcr_log_event( (int) $cart->id, (int) $send->id, 'restore_used' );

		return array(
			'state' => 'restored',
			'code'  => '',
		);
	}

	/**
	 * Returns the upper-case HTTP method of the current restore request.
	 *
	 * @return string
	 */
	protected function restore_request_method() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$method = '' !== $method ? strtoupper( $method ) : 'GET';

		// A restore replaces the visitor's cart and can fill their billing email with the
		// address the link was sent to. Another site could auto-submit a form that POSTs its
		// own restore link into a visitor's session, so a cross-site POST is treated like a
		// GET: it only shows the confirmation page, whose button posts from this site.
		if ( 'POST' === $method && $this->is_cross_site_request() ) {
			wcr_log( 'info', 'Cross-site restore POST shown the confirmation page.', array( 'code' => 'cross_site' ) );
			return 'GET';
		}

		return $method;
	}

	/**
	 * Whether the browser says the current request was sent from another site.
	 *
	 * Uses the Fetch Metadata header when the browser sends it, and otherwise
	 * compares the Origin header with this site's host. A request with neither
	 * header (an older browser, or a non-browser client) is not treated as
	 * cross-site.
	 *
	 * @return bool
	 */
	protected function is_cross_site_request() {
		$fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';

		if ( '' !== $fetch_site ) {
			return 'cross-site' === $fetch_site;
		}

		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) ) : '';

		if ( '' === $origin ) {
			return false;
		}

		$origin_host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );

		// "null" (an opaque origin) has no host and cannot be this site.
		if ( '' === $origin_host ) {
			return true;
		}

		$hosts = array( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );

		if ( isset( $_SERVER['HTTP_HOST'] ) ) {
			$hosts[] = strtolower( (string) wp_parse_url( 'http://' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ), PHP_URL_HOST ) );
		}

		return ! in_array( $origin_host, array_filter( $hosts ), true );
	}

	/**
	 * Renders the restore confirmation page and exits.
	 *
	 * The page holds a single button that POSTs back to the same signed URL, so
	 * the token stays in the query string and no cookie or nonce is needed.
	 *
	 * @param string $token Token string.
	 * @return void
	 */
	protected function render_restore_page( $token ) {
		$wcr_restore_url = add_query_arg(
			array(
				'wcr_action' => 'restore',
				'wcr_token'  => rawurlencode( (string) $token ),
			),
			home_url( '/' )
		);

		// The page is per-token; keep full-page caches and search engines away from it.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		status_header( 200 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );

		include WCR_PATH . 'templates/restore-confirm.php';
		exit;
	}

	/**
	 * Rejects a restore with the single generic notice and a log line.
	 *
	 * @param string $code Reason code, log-only.
	 * @return void
	 */
	protected function reject_restore( $code ) {
		wcr_log( 'info', 'Restore rejected.', array( 'code' => $code ) );

		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'This link is no longer valid.', 'woo-cart-rescue' ), 'error' );
		}

		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	/**
	 * Rebuilds the session cart from stored contents, skipping unpurchasable items.
	 *
	 * @param object $cart Cart row.
	 * @return void
	 */
	protected function rebuild_cart( $cart ) {
		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			return;
		}

		$contents = json_decode( (string) $cart->cart_contents, true );

		if ( ! is_array( $contents ) ) {
			return;
		}

		WC()->cart->empty_cart();

		$skipped = 0;

		foreach ( $contents as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}

			$product_id   = isset( $line['product_id'] ) ? (int) $line['product_id'] : 0;
			$variation_id = isset( $line['variation_id'] ) ? (int) $line['variation_id'] : 0;
			$quantity     = isset( $line['quantity'] ) ? max( 1, (int) $line['quantity'] ) : 1;
			$variation    = ( isset( $line['variation'] ) && is_array( $line['variation'] ) ) ? $line['variation'] : array();

			$product = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );

			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				++$skipped;
				continue;
			}

			$added = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation );

			if ( ! $added ) {
				++$skipped;
			}
		}

		if ( $skipped > 0 && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice(
				sprintf(
					/* translators: %d: number of saved items no longer available. */
					_n( '%d item from your saved cart is no longer available.', '%d items from your saved cart are no longer available.', $skipped, 'woo-cart-rescue' ),
					$skipped
				),
				'notice'
			);
		}
	}

	/**
	 * Applies the send's recovery coupon to the rebuilt cart when still valid.
	 *
	 * A missing or expired coupon is skipped silently so the shopper never sees a
	 * discount error on an otherwise successful restore. Public for testability.
	 *
	 * @param object $send Send row.
	 * @return void
	 */
	public function apply_recovery_coupon( $send ) {
		$code = isset( $send->coupon_code ) ? (string) $send->coupon_code : '';

		if ( '' === $code || ! function_exists( 'WC' ) || null === WC()->cart ) {
			return;
		}

		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) || ! class_exists( 'WC_Coupon' ) ) {
			return;
		}

		$coupon_id = wc_get_coupon_id_by_code( $code );

		if ( ! $coupon_id ) {
			return;
		}

		$coupon  = new WC_Coupon( $coupon_id );
		$expires = $coupon->get_date_expires();

		if ( $expires && $expires->getTimestamp() <= time() ) {
			return;
		}

		if ( WC()->cart->has_discount( $code ) ) {
			return;
		}

		if ( ! $this->coupon_allowed_for_session( $coupon ) ) {
			return;
		}

		WC()->cart->apply_coupon( $code );
	}

	/**
	 * Whether a recipient-locked coupon can apply in this session, priming it if so.
	 *
	 * Recovery coupons are restricted to the address the reminder went to, and
	 * WooCommerce checks that against the signed-in user's address and the
	 * cart's billing email. A guest opening the link in a fresh session has
	 * neither yet, so WooCommerce would refuse the coupon. The link came out of
	 * that inbox, so an empty billing email is filled with the recipient address,
	 * which also pre-fills checkout. When the session already belongs to someone
	 * else, the coupon is skipped silently, like an expired one.
	 *
	 * @param WC_Coupon $coupon Coupon about to be applied.
	 * @return bool
	 */
	protected function coupon_allowed_for_session( $coupon ) {
		$allowed = array_filter( array_map( 'strtolower', array_map( 'trim', (array) $coupon->get_email_restrictions() ) ) );

		if ( empty( $allowed ) ) {
			return true;
		}

		$customer = WC()->customer;
		$known    = array_filter(
			array_map(
				'strtolower',
				array(
					(string) wp_get_current_user()->user_email,
					$customer ? (string) $customer->get_billing_email() : '',
				)
			)
		);

		if ( array_intersect( $known, $allowed ) ) {
			return true;
		}

		if ( ! empty( $known ) || ! $customer ) {
			return false;
		}

		$customer->set_billing_email( reset( $allowed ) );
		$customer->save();

		return true;
	}

	/**
	 * Returns an open cart row to active with fresh activity.
	 *
	 * Conditional on the cart still being open: the restore validated the cart
	 * a moment earlier, but an order or an unsubscribe can close it before this
	 * runs, and a closed cart must not be reopened into the sweep.
	 *
	 * @param int $cart_id Cart row id.
	 * @return void
	 */
	protected function mark_cart_active( $cart_id ) {
		global $wpdb;

		$table = wcr_table( 'carts' );
		$now   = wcr_now();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'active', last_activity_at = %s, updated_at = %s WHERE id = %d AND status IN ('active','abandoned')",
				$now,
				$now,
				absint( $cart_id )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $updated ) {
			wcr_log( 'error', 'Failed to reactivate a restored cart.', array( 'cart_id' => absint( $cart_id ) ) );
		}
	}

	/**
	 * Stores the attribution keys on the WooCommerce session.
	 *
	 * @param int $cart_id Cart row id.
	 * @param int $send_id Send row id.
	 * @return void
	 */
	protected function set_attribution_session( $cart_id, $send_id ) {
		if ( ! function_exists( 'WC' ) || null === WC()->session ) {
			return;
		}

		$settings = wcr_get_settings();
		$window   = wcr_clamp( $settings['attribution_days'], 0, 365 ) * DAY_IN_SECONDS;

		WC()->session->set( 'wcr_recovery_cart_id', $cart_id );
		WC()->session->set( 'wcr_recovery_send_id', $send_id );
		WC()->session->set( 'wcr_recovery_expires', time() + $window );
	}
}
