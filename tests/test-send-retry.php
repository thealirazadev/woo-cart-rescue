<?php
/**
 * Integration tests for retrying failed sends with backoff.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers the bounded retry of a failed dispatch.
 */
class WCR_Test_Send_Retry extends WP_UnitTestCase {

	/**
	 * Resets settings and enables the step-1 email.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'wcr_settings', wcr_default_settings() );
		update_option( 'wcr_token_secret', str_repeat( 'a', 64 ) );
		update_option( 'woocommerce_wcr_recovery_step_1_settings', array( 'enabled' => 'yes' ) );
	}

	/**
	 * Returns a sender whose mailer always fails.
	 *
	 * @return WCR_Sender
	 */
	protected function failing_sender() {
		return new class() extends WCR_Sender {
			/**
			 * Simulates a mailer error.
			 *
			 * @param object $send   Send row.
			 * @param object $cart   Cart row.
			 * @param string $token  Token.
			 * @param array  $coupon Coupon context.
			 * @return bool
			 */
			protected function dispatch( $send, $cart, $token, $coupon = array() ) {
				return false;
			}
		};
	}

	/**
	 * Seeds an abandoned cart with a scheduled step-1 send; returns [cart_id, send_id].
	 *
	 * @return array
	 */
	protected function seed() {
		global $wpdb;

		$now = wcr_now();

		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'         => 'key-' . wp_generate_password( 8, false ),
				'email'            => 'retry@example.com',
				'consent'          => 1,
				'cart_contents'    => wp_json_encode(
					array(
						array(
							'product_id' => 10,
							'quantity'   => 1,
							'line_total' => 5.0,
						),
					)
				),
				'cart_total'       => 5.0,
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
	 * Counts email_failed events for a send.
	 *
	 * @param int $send_id Send id.
	 * @return int
	 */
	protected function failures( $send_id ) {
		global $wpdb;
		$table = wcr_table( 'events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion against a trusted table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE send_id = %d AND type = 'email_failed'", $send_id ) );
	}

	/**
	 * A first failure puts the send back to scheduled with a backoff and a queued action.
	 *
	 * @return void
	 */
	public function test_first_failure_schedules_a_retry() {
		list( , $send_id ) = $this->seed();
		$before            = time();

		$this->failing_sender()->handle( $send_id );

		$row = wcr_get_send( $send_id );
		$this->assertSame( 'scheduled', $row->status );
		$this->assertSame( 1, (int) $row->attempts );
		$this->assertNull( $row->token_hash );
		$this->assertGreaterThanOrEqual( $before + ( 15 * MINUTE_IN_SECONDS ), strtotime( $row->scheduled_for . ' UTC' ) );
		$this->assertSame( 1, $this->failures( $send_id ) );

		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$this->assertNotFalse( as_next_scheduled_action( 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' ) );
		}
	}

	/**
	 * After MAX_ATTEMPTS dispatches the send fails for good and nothing is chained.
	 *
	 * @return void
	 */
	public function test_send_fails_after_max_attempts() {
		list( $cart_id, $send_id ) = $this->seed();
		$sender                    = $this->failing_sender();

		for ( $i = 0; $i < WCR_Sender::MAX_ATTEMPTS; $i++ ) {
			$sender->handle( $send_id );
		}

		$row = wcr_get_send( $send_id );
		$this->assertSame( 'failed', $row->status );
		$this->assertSame( WCR_Sender::MAX_ATTEMPTS, (int) $row->attempts );
		$this->assertSame( WCR_Sender::MAX_ATTEMPTS, $this->failures( $send_id ) );

		// A further run of a stale action is a no-op.
		$sender->handle( $send_id );
		$this->assertSame( 'failed', wcr_get_send( $send_id )->status );

		global $wpdb;
		$table = wcr_table( 'sends' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion against a trusted table.
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE cart_id = %d", $cart_id ) ) );
	}

	/**
	 * A step whose email is switched off cannot succeed on a retry, so it fails at once.
	 *
	 * @return void
	 */
	public function test_disabled_step_email_fails_without_retry() {
		update_option( 'woocommerce_wcr_recovery_step_1_settings', array( 'enabled' => 'no' ) );
		list( , $send_id ) = $this->seed();

		( new WCR_Sender() )->handle( $send_id );

		$row = wcr_get_send( $send_id );
		$this->assertSame( 'failed', $row->status );
		$this->assertSame( 1, (int) $row->attempts );
	}

	/**
	 * The coupon minted for an undelivered email is deleted.
	 *
	 * @return void
	 */
	public function test_undelivered_coupon_is_deleted() {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			$this->markTestSkipped( 'WooCommerce coupons unavailable.' );
		}

		$settings                       = wcr_default_settings();
		$settings['coupon_enabled']     = true;
		$settings['steps']              = wcr_step_defaults();
		$settings['steps'][1]['coupon'] = true;
		update_option( 'wcr_settings', $settings );

		list( , $send_id ) = $this->seed();

		$this->failing_sender()->handle( $send_id );

		$this->assertNull( wcr_get_send( $send_id )->coupon_code );

		$coupons = get_posts(
			array(
				'post_type'   => 'shop_coupon',
				'post_status' => 'any',
				'fields'      => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test lookup.
				'meta_key'    => '_wcr_send_id',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test lookup.
				'meta_value'  => $send_id,
			)
		);
		$this->assertSame( array(), $coupons );
	}

	/**
	 * Resuming a failed step starts its attempt count again.
	 *
	 * @return void
	 */
	public function test_resume_resets_attempts() {
		global $wpdb;
		list( $cart_id, $send_id ) = $this->seed();

		$wpdb->update(
			wcr_table( 'sends' ),
			array(
				'status'   => 'failed',
				'attempts' => WCR_Sender::MAX_ATTEMPTS,
			),
			array( 'id' => $send_id )
		);

		$this->assertSame( $send_id, wcr_enqueue_send( $cart_id, 1, wcr_now() ) );

		$row = wcr_get_send( $send_id );
		$this->assertSame( 'scheduled', $row->status );
		$this->assertSame( 0, (int) $row->attempts );
	}
}
