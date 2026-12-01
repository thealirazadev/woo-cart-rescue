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
}
