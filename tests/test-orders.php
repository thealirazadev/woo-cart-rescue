<?php
/**
 * Integration tests for order-driven sequence cancellation.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers cancellation on order placement.
 */
class WCR_Test_Orders extends WP_UnitTestCase {

	/**
	 * Resets settings before each test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'wcr_settings', wcr_default_settings() );
	}

	/**
	 * Seeds an abandoned cart with a scheduled send for an email.
	 *
	 * @param string $email Cart email.
	 * @return array [cart_id, send_id]
	 */
	protected function seed( $email ) {
		global $wpdb;

		$now = wcr_now();
		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'         => 'key-' . wp_generate_password( 8, false ),
				'email'            => $email,
				'consent'          => 1,
				'cart_contents'    => wp_json_encode(
					array(
						array(
							'product_id' => 1,
							'quantity'   => 1,
						),
					)
				),
				'cart_total'       => 12.0,
				'currency'         => 'USD',
				'status'           => 'abandoned',
				'last_activity_at' => $now,
				'abandoned_at'     => $now,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		$cart_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			wcr_table( 'sends' ),
			array(
				'cart_id'       => $cart_id,
				'step'          => 1,
				'status'        => 'scheduled',
				'scheduled_for' => $now,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);

		return array( $cart_id, (int) $wpdb->insert_id );
	}

	/**
	 * Takes the payment for an order: moves it to processing, as a gateway does.
	 *
	 * The plugin's own order handler is registered at load, so the status change
	 * reaches it through woocommerce_order_status_changed.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order Fresh copy of the paid order.
	 */
	protected function pay( $order ) {
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'processing' );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Paying for an order placed for the cart email completes it and cancels the send.
	 *
	 * @return void
	 */
	public function test_order_completes_cart_and_cancels_send() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'buyer@example.com' );

		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->pay( $order );

		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 'cancelled', wcr_get_send( $send_id )->status );
	}

	/**
	 * The Store API hook (Cart and Checkout blocks) is registered.
	 *
	 * @return void
	 */
	public function test_store_api_checkout_hook_is_registered() {
		$orders = new WCR_Orders();
		$orders->register();

		$this->assertSame( 10, has_action( 'woocommerce_checkout_order_processed', array( $orders, 'on_order_processed' ) ) );
		$this->assertSame( 10, has_action( 'woocommerce_store_api_checkout_order_processed', array( $orders, 'on_order_processed' ) ) );
		$this->assertSame( 10, has_action( 'woocommerce_order_status_changed', array( $orders, 'on_order_status_changed' ) ) );
	}

	/**
	 * A paid block checkout order, passed as an object, completes the cart and cancels the send.
	 *
	 * @return void
	 */
	public function test_store_api_order_object_completes_cart() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'blocks@example.com' );

		$order = wc_create_order();
		$order->set_billing_email( 'blocks@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order );
		$this->pay( $order );

		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 'cancelled', wcr_get_send( $send_id )->status );
	}

	/**
	 * Running the checkout handler twice and changing the paid status again leaves one event.
	 *
	 * @return void
	 */
	public function test_repeated_order_hook_is_idempotent() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		global $wpdb;
		list( $cart_id ) = $this->seed( 'twice@example.com' );

		$order = wc_create_order();
		$order->set_billing_email( 'twice@example.com' );
		$order->save();

		$handler = new WCR_Orders();
		$handler->on_order_processed( $order );
		$handler->on_order_processed( $order->get_id() );

		$paid = $this->pay( $order );
		$paid->set_status( 'completed' );
		$paid->save();

		$table = wcr_table( 'events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion against a trusted table.
		$events = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE cart_id = %d AND type = 'order_completed'", $cart_id ) );

		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 1, $events );
	}

	/**
	 * Anything that is not an order is ignored.
	 *
	 * @return void
	 */
	public function test_non_order_argument_is_ignored() {
		list( $cart_id ) = $this->seed( 'noop@example.com' );

		( new WCR_Orders() )->on_order_processed( new stdClass() );
		( new WCR_Orders() )->on_order_processed( 0 );

		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );
	}

	/**
	 * An unrelated order does not touch the cart.
	 *
	 * @return void
	 */
	public function test_unrelated_order_leaves_cart() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'buyer@example.com' );

		$order = wc_create_order();
		$order->set_billing_email( 'someone-else@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->pay( $order );

		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 'scheduled', wcr_get_send( $send_id )->status );
	}

	/**
	 * Initializes a WooCommerce session for attribution keys.
	 *
	 * @return void
	 */
	protected function init_session() {
		WC()->session = new WC_Session_Handler();
		WC()->session->init();
	}

	/**
	 * An order within the attribution window marks the cart recovered.
	 *
	 * @return void
	 */
	public function test_order_in_window_is_recovered() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'buyer@example.com' );

		$this->init_session();
		WC()->session->set( 'wcr_recovery_cart_id', $cart_id );
		WC()->session->set( 'wcr_recovery_send_id', $send_id );
		WC()->session->set( 'wcr_recovery_expires', time() + HOUR_IN_SECONDS );

		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->pay( $order );

		$cart = wcr_get_cart( $cart_id );
		$this->assertSame( 'recovered', $cart->status );
		$this->assertSame( (int) $order->get_id(), (int) $cart->recovered_order_id );
		$this->assertSame( $cart_id, (int) wc_get_order( $order->get_id() )->get_meta( '_wcr_recovered_cart_id' ) );
	}

	/**
	 * An order after the window has expired is completed, not recovered.
	 *
	 * @return void
	 */
	public function test_order_outside_window_is_completed() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'buyer@example.com' );

		$this->init_session();
		WC()->session->set( 'wcr_recovery_cart_id', $cart_id );
		WC()->session->set( 'wcr_recovery_send_id', $send_id );
		WC()->session->set( 'wcr_recovery_expires', time() - 10 );

		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->pay( $order );

		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
	}

	/**
	 * An order with no restore click is completed, not recovered.
	 *
	 * @return void
	 */
	public function test_order_without_restore_is_completed() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id ) = $this->seed( 'buyer@example.com' );

		$this->init_session();

		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->pay( $order );

		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
	}

	/**
	 * An order paid while a send is still scheduled stops it from mailing.
	 *
	 * Mirrors the documented race: the order handler flips the cart off abandoned and
	 * cancels the send before the worker runs, so the worker finds a non-scheduled row
	 * and dispatches nothing.
	 *
	 * @return void
	 */
	public function test_order_in_flight_stops_pending_send() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		update_option( 'wcr_token_secret', str_repeat( 'a', 64 ) );

		$this->init_session();
		list( $cart_id, $send_id ) = $this->seed( 'inflight@example.com' );

		$order = wc_create_order();
		$order->set_billing_email( 'inflight@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->pay( $order );

		// Paying sends WooCommerce's own order emails (new order, processing).
		// Start counting after them, so only the worker's mail is measured.
		if ( function_exists( 'reset_phpmailer_instance' ) ) {
			reset_phpmailer_instance();
		}

		// The worker fires after the order has already cancelled the send.
		( new WCR_Sender() )->handle( $send_id );

		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 'cancelled', wcr_get_send( $send_id )->status );

		$sent = ( isset( $GLOBALS['phpmailer'] ) && isset( $GLOBALS['phpmailer']->mock_sent ) ) ? count( $GLOBALS['phpmailer']->mock_sent ) : 0;
		$this->assertSame( 0, $sent );
	}

	/**
	 * A later pending step is cancelled when an order is paid.
	 *
	 * @return void
	 */
	public function test_order_cancels_later_pending_step() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		global $wpdb;
		list( $cart_id ) = $this->seed( 'multi@example.com' );

		// Step 1 already sent; step 3 pending.
		$wpdb->update( wcr_table( 'sends' ), array( 'status' => 'sent' ), array( 'cart_id' => $cart_id ) );
		$wpdb->insert(
			wcr_table( 'sends' ),
			array(
				'cart_id'       => $cart_id,
				'step'          => 3,
				'status'        => 'scheduled',
				'scheduled_for' => wcr_now(),
				'created_at'    => wcr_now(),
				'updated_at'    => wcr_now(),
			)
		);

		$order = wc_create_order();
		$order->set_billing_email( 'multi@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->pay( $order );

		$table = wcr_table( 'sends' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion against a trusted table.
		$step_three = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE cart_id = %d AND step = %d", $cart_id, 3 ) );
		$this->assertSame( 'cancelled', $step_three );
	}

	/**
	 * An order that is placed but not paid leaves the cart open and its reminder scheduled.
	 *
	 * @return void
	 */
	public function test_unpaid_order_keeps_cart_open() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'unpaid@example.com' );

		$order = wc_create_order();
		$order->set_billing_email( 'unpaid@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );

		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 'scheduled', wcr_get_send( $send_id )->status );
		$this->assertSame( $cart_id, (int) wc_get_order( $order->get_id() )->get_meta( '_wcr_cart_id' ) );
	}

	/**
	 * A failed payment keeps the reminders going.
	 *
	 * @return void
	 */
	public function test_failed_payment_keeps_reminders() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'declined@example.com' );

		$order = wc_create_order();
		$order->set_billing_email( 'declined@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );

		$failed = wc_get_order( $order->get_id() );
		$failed->set_status( 'failed' );
		$failed->save();

		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 'scheduled', wcr_get_send( $send_id )->status );
	}

	/**
	 * Attribution taken at checkout holds when the payment is confirmed without a session.
	 *
	 * @return void
	 */
	public function test_recovery_attribution_survives_until_payment() {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce order helpers unavailable.' );
		}

		list( $cart_id, $send_id ) = $this->seed( 'later@example.com' );

		$this->init_session();
		WC()->session->set( 'wcr_recovery_cart_id', $cart_id );
		WC()->session->set( 'wcr_recovery_send_id', $send_id );
		WC()->session->set( 'wcr_recovery_expires', time() + HOUR_IN_SECONDS );

		$order = wc_create_order();
		$order->set_billing_email( 'later@example.com' );
		$order->save();

		( new WCR_Orders() )->on_order_processed( $order->get_id() );
		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );

		// A gateway callback confirms the payment in a request with no shopper session.
		WC()->session = null;
		$this->pay( $order );
		$this->init_session();

		$cart = wcr_get_cart( $cart_id );
		$this->assertSame( 'recovered', $cart->status );
		$this->assertSame( (int) $order->get_id(), (int) $cart->recovered_order_id );
	}
}
