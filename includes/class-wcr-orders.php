<?php
/**
 * Order handling: sequence cancellation and recovery attribution.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cancels the sequence and attributes recovered orders once they are paid.
 */
class WCR_Orders {

	/**
	 * Order meta holding the cart row an order was placed from.
	 */
	const CART_META = '_wcr_cart_id';

	/**
	 * Order meta holding the recovery send an order is attributed to, when it was
	 * placed inside the attribution window.
	 */
	const SEND_META = '_wcr_recovery_send_id';

	/**
	 * Registers the order hook.
	 *
	 * @return void
	 */
	public function register() {
		// Classic (shortcode) checkout passes the order id.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_order_processed' ), 10, 1 );
		// The Cart and Checkout blocks go through the Store API, which never fires the
		// classic hook and passes the order object instead.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_order_processed' ), 10, 1 );
		// The cart is closed when the order becomes a purchase, which for most
		// gateways happens after checkout, often in a later request.
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 10, 4 );
	}

	/**
	 * Links a new order to the cart it was placed from, without closing the cart.
	 *
	 * Checkout creates the order before the payment is taken. A declined card or
	 * a shopper who leaves the gateway leaves an unpaid order behind, and that
	 * cart is exactly what the reminders exist to recover, so the cart stays
	 * open here. The cart row and, inside the attribution window, the recovery
	 * send are stored on the order, because the payment is often confirmed in a
	 * gateway callback that has no shopper session. on_order_status_changed()
	 * closes the cart once the order reaches a purchase status. An order that is
	 * already a purchase when this runs is closed straight away.
	 *
	 * Safe to run more than once for the same order (a retried payment reuses
	 * the order): the first link is kept.
	 *
	 * @param int|WC_Order $order_or_id Order id (classic checkout) or order object (Store API).
	 * @return void
	 */
	public function on_order_processed( $order_or_id ) {
		$order = $this->resolve_order( $order_or_id );

		if ( ! $order ) {
			return;
		}

		if ( (int) $order->get_meta( self::CART_META ) <= 0 ) {
			$recovery = $this->get_recovery_session();

			// Prefer the restored cart for attribution; otherwise match the order.
			$cart = $recovery ? wcr_get_cart( $recovery['cart_id'] ) : null;

			if ( ! $cart ) {
				$cart = $this->find_cart( $order );
			}

			if ( $cart ) {
				$in_window = $recovery && (int) $cart->id === (int) $recovery['cart_id'] && time() < (int) $recovery['expires'];

				$order->update_meta_data( self::CART_META, absint( $cart->id ) );

				if ( $in_window ) {
					$order->update_meta_data( self::SEND_META, absint( $recovery['send_id'] ) );
				}

				$order->save();
			}
		}

		$this->clear_recovery_session();

		if ( $this->is_purchase( $order ) ) {
			$this->close_for_order( $order );
		}
	}

	/**
	 * Closes the order's cart when the order reaches a purchase status.
	 *
	 * Purchase statuses come from wcr_purchase_order_statuses(): paid statuses
	 * plus on-hold by default. Pending, failed and cancelled orders leave the
	 * cart open, so its reminders keep going.
	 *
	 * @param int           $order_id Order id.
	 * @param string        $from     Previous status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order object, when WooCommerce passes it.
	 * @return void
	 */
	public function on_order_status_changed( $order_id, $from = '', $to = '', $order = null ) {
		if ( ! in_array( (string) $to, wcr_purchase_order_statuses(), true ) ) {
			return;
		}

		$order = $this->resolve_order( $order ? $order : $order_id );

		if ( $order ) {
			$this->close_for_order( $order );
		}
	}

	/**
	 * Marks the order's cart recovered or completed and stops its sequence.
	 *
	 * The cart status is moved off abandoned before sends are cancelled so an
	 * in-flight worker's recheck sees the closed state and does not mail. Every
	 * transition is conditional on an open cart status, so repeated status
	 * changes log one event.
	 *
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	protected function close_for_order( $order ) {
		$order_id = (int) $order->get_id();
		$cart_id  = (int) $order->get_meta( self::CART_META );

		if ( $cart_id > 0 ) {
			// The order was linked at checkout; only that cart is closed by it.
			$cart = wcr_get_cart( $cart_id );
		} else {
			// Orders placed before this link existed, or created outside checkout.
			// The status may be changed by an admin or a gateway callback, so the
			// current session is not the customer's and is not consulted.
			$cart = $this->find_cart( $order, false );
		}

		if ( ! $cart || ! $this->is_open( $cart ) ) {
			return;
		}

		$send_id = (int) $order->get_meta( self::SEND_META );

		if ( $send_id > 0 ) {
			if ( $this->mark_recovered( $cart, $order ) ) {
				wcr_log_event( (int) $cart->id, $send_id, 'order_recovered', array( 'order_id' => absint( $order_id ) ) );
			}
		} elseif ( $this->complete_cart( (int) $cart->id ) ) {
			wcr_log_event( (int) $cart->id, null, 'order_completed', array( 'order_id' => absint( $order_id ) ) );
		}

		wcr_cancel_pending_sends( (int) $cart->id );
	}

	/**
	 * Whether an order's status counts as a purchase.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	protected function is_purchase( $order ) {
		return in_array( (string) $order->get_status(), wcr_purchase_order_statuses(), true );
	}

	/**
	 * Normalizes the hook argument to an order object.
	 *
	 * @param int|WC_Order $order_or_id Order id or order object.
	 * @return WC_Order|null
	 */
	protected function resolve_order( $order_or_id ) {
		if ( is_object( $order_or_id ) ) {
			return ( $order_or_id instanceof WC_Order ) ? $order_or_id : null;
		}

		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$order = wc_get_order( absint( $order_or_id ) );

		return ( $order instanceof WC_Order ) ? $order : null;
	}

	/**
	 * Reads the restore attribution keys from the WooCommerce session.
	 *
	 * @return array|null
	 */
	protected function get_recovery_session() {
		if ( ! function_exists( 'WC' ) || null === WC()->session ) {
			return null;
		}

		$cart_id = (int) WC()->session->get( 'wcr_recovery_cart_id' );

		if ( $cart_id <= 0 ) {
			return null;
		}

		return array(
			'cart_id' => $cart_id,
			'send_id' => (int) WC()->session->get( 'wcr_recovery_send_id' ),
			'expires' => (int) WC()->session->get( 'wcr_recovery_expires' ),
		);
	}

	/**
	 * Clears the restore attribution keys from the session.
	 *
	 * @return void
	 */
	protected function clear_recovery_session() {
		if ( ! function_exists( 'WC' ) || null === WC()->session ) {
			return;
		}

		WC()->session->set( 'wcr_recovery_cart_id', null );
		WC()->session->set( 'wcr_recovery_send_id', null );
		WC()->session->set( 'wcr_recovery_expires', null );
	}

	/**
	 * Marks a cart recovered.
	 *
	 * @param object   $cart  Cart row.
	 * @param WC_Order $order Order object.
	 * @return bool Whether the cart was open and is now recovered.
	 */
	protected function mark_recovered( $cart, $order ) {
		global $wpdb;

		$table = wcr_table( 'carts' );
		$now   = wcr_now();
		$total = (float) $order->get_total();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'recovered', recovered_order_id = %d, recovered_total = %f, recovered_at = %s, updated_at = %s WHERE id = %d AND status IN ('active','abandoned')",
				(int) $order->get_id(),
				$total,
				$now,
				$now,
				absint( $cart->id )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $updated ) {
			$order->update_meta_data( '_wcr_recovered_cart_id', absint( $cart->id ) );
			$order->save();
		}

		return (bool) $updated;
	}

	/**
	 * Locates the plugin cart row for an order by session key, user, then email.
	 *
	 * @param WC_Order $order       Order object.
	 * @param bool     $use_session Whether the current session is the shopper's.
	 * @return object|null
	 */
	protected function find_cart( $order, $use_session = true ) {
		if ( $use_session && function_exists( 'WC' ) && WC()->session ) {
			$key = (string) WC()->session->get_customer_id();

			if ( '' !== $key ) {
				$cart = wcr_get_cart_by_key( $key );

				if ( $cart && $this->is_open( $cart ) ) {
					return $cart;
				}
			}
		}

		$user_id = (int) $order->get_user_id();

		if ( $user_id > 0 ) {
			$cart = $this->find_latest_open( 'user_id', $user_id );

			if ( $cart ) {
				return $cart;
			}
		}

		$email = $order->get_billing_email();

		if ( $email ) {
			return $this->find_latest_open( 'email', $email );
		}

		return null;
	}

	/**
	 * Whether a cart is still in an open (cancellable) state.
	 *
	 * @param object $cart Cart row.
	 * @return bool
	 */
	protected function is_open( $cart ) {
		return in_array( $cart->status, array( 'active', 'abandoned' ), true );
	}

	/**
	 * Finds the most recent open cart matching a column value.
	 *
	 * @param string     $column One of user_id or email.
	 * @param int|string $value  Value to match.
	 * @return object|null
	 */
	protected function find_latest_open( $column, $value ) {
		global $wpdb;

		$table = wcr_table( 'carts' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
		if ( 'user_id' === $column ) {
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND status IN ('active','abandoned') ORDER BY updated_at DESC LIMIT 1", (int) $value )
			);
		} else {
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s AND status IN ('active','abandoned') ORDER BY updated_at DESC LIMIT 1", (string) $value )
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? $row : null;
	}

	/**
	 * Marks an open cart completed.
	 *
	 * @param int $cart_id Cart row id.
	 * @return bool Whether the cart was open and is now completed.
	 */
	protected function complete_cart( $cart_id ) {
		global $wpdb;

		$table = wcr_table( 'carts' );
		$now   = wcr_now();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$updated = $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET status = 'completed', updated_at = %s WHERE id = %d AND status IN ('active','abandoned')", $now, absint( $cart_id ) )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (bool) $updated;
	}
}
