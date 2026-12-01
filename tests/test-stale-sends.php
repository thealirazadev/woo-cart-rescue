<?php
/**
 * Integration tests for recovering sends stuck in the sending state.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers WCR_Stale_Sends::recover().
 */
class WCR_Test_Stale_Sends extends WP_UnitTestCase {

	/**
	 * Resets settings and the token secret.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'wcr_settings', wcr_default_settings() );
		update_option( 'wcr_token_secret', str_repeat( 'a', 64 ) );
	}

	/**
	 * Seeds a cart and a send in the given state, last touched $age_minutes ago.
	 *
	 * @param string $cart_status Cart status.
	 * @param string $send_status Send status.
	 * @param int    $age_minutes Minutes since the send row was last updated.
	 * @return array{0:int,1:int} Cart id and send id.
	 */
	protected function seed( $cart_status, $send_status, $age_minutes ) {
		global $wpdb;

		$now     = wcr_now();
		$touched = gmdate( 'Y-m-d H:i:s', time() - ( $age_minutes * MINUTE_IN_SECONDS ) );

		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'         => 'key-' . wp_generate_password( 8, false ),
				'email'            => 'stalled@example.com',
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
				'status'           => $cart_status,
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
				'status'        => $send_status,
				'scheduled_for' => $touched,
				'created_at'    => $touched,
				'updated_at'    => $touched,
			)
		);

		return array( $cart_id, (int) $wpdb->insert_id );
	}

	/**
	 * Counts send_stalled events for a send.
	 *
	 * @param int $send_id Send id.
	 * @return int
	 */
	protected function stalls( $send_id ) {
		global $wpdb;
		$table = wcr_table( 'events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion against a trusted table name.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE send_id = %d AND type = 'send_stalled'", $send_id ) );
	}

	/**
	 * Ages a send row so it looks stale again.
	 *
	 * @param int    $send_id Send id.
	 * @param string $status  Status to set.
	 * @return void
	 */
	protected function make_stale( $send_id, $status = 'sending' ) {
		global $wpdb;
		$wpdb->update(
			wcr_table( 'sends' ),
			array(
				'status'     => $status,
				'updated_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			),
			array( 'id' => $send_id )
		);
	}

	/**
	 * A send stuck in sending on an abandoned cart goes back on the queue.
	 *
	 * @return void
	 */
	public function test_stale_send_is_requeued() {
		list( , $send_id ) = $this->seed( 'abandoned', 'sending', 60 );

		( new WCR_Stale_Sends() )->recover();

		$this->assertSame( 'scheduled', wcr_get_send( $send_id )->status );
		$this->assertSame( 1, $this->stalls( $send_id ) );

		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$this->assertNotFalse( as_next_scheduled_action( 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' ) );
		}
	}

	/**
	 * A send that stalls a second time is failed, not requeued again.
	 *
	 * @return void
	 */
	public function test_second_stall_is_failed() {
		list( , $send_id ) = $this->seed( 'abandoned', 'sending', 60 );
		$recovery          = new WCR_Stale_Sends();

		$recovery->recover();
		$this->make_stale( $send_id );
		$recovery->recover();

		$this->assertSame( 'failed', wcr_get_send( $send_id )->status );
		$this->assertSame( 2, $this->stalls( $send_id ) );
	}

	/**
	 * A send still inside the threshold is left to its worker.
	 *
	 * @return void
	 */
	public function test_recent_sending_row_is_left_alone() {
		list( , $send_id ) = $this->seed( 'abandoned', 'sending', 5 );

		( new WCR_Stale_Sends() )->recover();

		$this->assertSame( 'sending', wcr_get_send( $send_id )->status );
		$this->assertSame( 0, $this->stalls( $send_id ) );
	}

	/**
	 * A stale send for a cart that has since been ordered is failed, not requeued.
	 *
	 * @return void
	 */
	public function test_stale_send_for_finished_cart_is_failed() {
		list( , $send_id ) = $this->seed( 'completed', 'sending', 60 );

		( new WCR_Stale_Sends() )->recover();

		$this->assertSame( 'failed', wcr_get_send( $send_id )->status );
		$this->assertSame( 1, $this->stalls( $send_id ) );
	}

	/**
	 * Rows in other states are never touched.
	 *
	 * @return void
	 */
	public function test_other_states_are_ignored() {
		list( , $scheduled ) = $this->seed( 'abandoned', 'scheduled', 60 );
		list( , $sent )      = $this->seed( 'abandoned', 'sent', 60 );

		( new WCR_Stale_Sends() )->recover();

		$this->assertSame( 'scheduled', wcr_get_send( $scheduled )->status );
		$this->assertSame( 'sent', wcr_get_send( $sent )->status );
	}

	/**
	 * Mints a recovery coupon for a send and stores its code on the row.
	 *
	 * @param int $send_id Send id.
	 * @return string Coupon code.
	 */
	protected function attach_coupon( $send_id ) {
		global $wpdb;

		$code = wcr_generate_recovery_coupon(
			$send_id,
			array(
				'coupon_type'          => 'percent',
				'coupon_amount'        => 10,
				'coupon_validity_days' => 7,
			)
		);
		$this->assertNotSame( '', $code );

		$wpdb->update( wcr_table( 'sends' ), array( 'coupon_code' => $code ), array( 'id' => $send_id ) );

		return $code;
	}

	/**
	 * Whether a coupon with this code still exists.
	 *
	 * @param string $code Coupon code.
	 * @return bool
	 */
	protected function coupon_exists( $code ) {
		return (bool) wc_get_coupon_id_by_code( $code );
	}

	/**
	 * Reads the meta of the newest send_stalled event for a send.
	 *
	 * @param int $send_id Send id.
	 * @return array
	 */
	protected function stall_meta( $send_id ) {
		global $wpdb;
		$table = wcr_table( 'events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion against a trusted table name.
		$meta = $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$table} WHERE send_id = %d AND type = 'send_stalled' ORDER BY id DESC LIMIT 1", $send_id ) );

		return (array) json_decode( (string) $meta, true );
	}

	/**
	 * A stalled send that is failed for good takes its undelivered coupon with it.
	 *
	 * @return void
	 */
	public function test_failed_stale_send_voids_its_coupon() {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}

		list( , $send_id ) = $this->seed( 'completed', 'sending', 60 );
		$code              = $this->attach_coupon( $send_id );

		( new WCR_Stale_Sends() )->recover();

		$send = wcr_get_send( $send_id );
		$this->assertSame( 'failed', $send->status );
		$this->assertNull( $send->coupon_code );
		$this->assertFalse( $this->coupon_exists( $code ) );
		$this->assertSame( 1, (int) $this->stall_meta( $send_id )['coupon_voided'] );
	}

	/**
	 * A requeued send drops the old coupon, since the retry mints a fresh one.
	 *
	 * @return void
	 */
	public function test_requeued_stale_send_voids_the_old_coupon() {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}

		list( , $send_id ) = $this->seed( 'abandoned', 'sending', 60 );
		$code              = $this->attach_coupon( $send_id );

		( new WCR_Stale_Sends() )->recover();

		$send = wcr_get_send( $send_id );
		$this->assertSame( 'scheduled', $send->status );
		$this->assertNull( $send->coupon_code );
		$this->assertFalse( $this->coupon_exists( $code ) );
	}

	/**
	 * A coupon that was already redeemed is kept: that email evidently went out.
	 *
	 * @return void
	 */
	public function test_redeemed_coupon_is_kept() {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}

		list( , $send_id ) = $this->seed( 'completed', 'sending', 60 );
		$code              = $this->attach_coupon( $send_id );

		$coupon = new WC_Coupon( $code );
		$coupon->set_usage_count( 1 );
		$coupon->save();

		( new WCR_Stale_Sends() )->recover();

		$this->assertSame( 'failed', wcr_get_send( $send_id )->status );
		$this->assertTrue( $this->coupon_exists( $code ) );
		$this->assertSame( 0, (int) $this->stall_meta( $send_id )['coupon_voided'] );
	}

	/**
	 * A code on the row that belongs to another send, or was not generated by
	 * the plugin, is never deleted.
	 *
	 * @return void
	 */
	public function test_foreign_coupon_is_never_deleted() {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}

		global $wpdb;

		list( , $other_send ) = $this->seed( 'abandoned', 'sent', 60 );
		$other_code           = $this->attach_coupon( $other_send );

		$manual = new WC_Coupon();
		$manual->set_code( 'summer-sale' );
		$manual->set_amount( 5 );
		$manual->save();

		list( , $first )  = $this->seed( 'completed', 'sending', 60 );
		list( , $second ) = $this->seed( 'completed', 'sending', 60 );
		$wpdb->update( wcr_table( 'sends' ), array( 'coupon_code' => $other_code ), array( 'id' => $first ) );
		$wpdb->update( wcr_table( 'sends' ), array( 'coupon_code' => 'summer-sale' ), array( 'id' => $second ) );

		( new WCR_Stale_Sends() )->recover();

		$this->assertSame( 'failed', wcr_get_send( $first )->status );
		$this->assertSame( 'failed', wcr_get_send( $second )->status );
		$this->assertTrue( $this->coupon_exists( $other_code ) );
		$this->assertTrue( $this->coupon_exists( 'summer-sale' ) );
	}
}
